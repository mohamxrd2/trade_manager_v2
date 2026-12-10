<?php

use App\Models\Article;
use App\Models\Operation;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/sync-changes-schema.php';

/*
|--------------------------------------------------------------------------
| feat/offline-review (étape D5, côté API) — ventes reçues hors ligne « à
| valider » : liste, compteurs, validation et annulation avec raison par le
| propriétaire. Annuler remet le stock et retire la vente de TOUS les totaux
| (y compris la courbe du tableau de bord et la valeur du stock, qui
| comptaient jusqu'ici les ventes supprimées).
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createSyncChangesTestSchema();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
});

function reviewOwner(): User
{
    return User::create([
        'first_name' => 'Awa', 'last_name' => 'Koné', 'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test', 'password' => 'irrelevant',
    ]);
}

function reviewManager(User $owner): User
{
    return User::create([
        'account_id' => $owner->id, 'role' => 'manager', 'first_name' => 'Koffi', 'last_name' => 'Manager',
        'username' => 'manager_' . Str::random(6), 'password' => 'irrelevant',
    ]);
}

function reviewArticle(User $owner, int $quantity = 10, float $price = 5000): Article
{
    return Article::create(['user_id' => $owner->id, 'name' => 'Savon ' . Str::random(3), 'sale_price' => $price, 'quantity' => $quantity, 'type' => 'simple']);
}

/** Vente hors ligne envoyée par la synchro. */
function reviewSync($test, User $user, Article $article, int $quantity, string $occurredAt, float $price = 5000): array
{
    return $test->actingAs($user)->postJson('/api/sync/operations', ['items' => [[
        'kind' => 'operation',
        'idempotency_key' => (string) Str::uuid(),
        'data' => [
            'id' => (string) Str::uuid(),
            'type' => 'sale',
            'payment_method' => 'especes',
            'offline_code' => 'H-TEL1-' . random_int(1000, 9999),
            'occurred_at' => $occurredAt,
            'lines' => [['article_id' => $article->id, 'quantity' => $quantity, 'unit_price' => $price]],
        ],
    ]]])->assertOk()->json('data.results.0');
}

test('liste « à valider » (review_status=pending) et ventes signalées (flagged) ; compteurs', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 2);
    $old = reviewSync($this, $owner, $article, 1, '2026-11-20T09:00:00Z');                 // à valider
    $mismatch = reviewSync($this, $owner, $article, 1, '2026-12-01T09:00:00Z', price: 4500); // écart de prix
    $short = reviewSync($this, $owner, $article, 3, '2026-12-01T09:30:00Z');                // stock négatif
    $normal = reviewSync($this, $owner, reviewArticle($owner), 1, '2026-12-01T09:45:00Z');

    $pending = $this->actingAs($owner)->getJson('/api/operations?review_status=pending')->assertOk()->json('data');
    expect(collect($pending)->pluck('id')->all())->toBe([$old['id']]);
    expect($pending[0]['review_reason'])->toBe('too_old');

    $flagged = $this->actingAs($owner)->getJson('/api/operations?flagged=1')->assertOk()->json('data');
    expect(collect($flagged)->pluck('id')->sort()->values()->all())->toBe(collect([$mismatch['id'], $short['id']])->sort()->values()->all());
    expect(collect($flagged)->pluck('id'))->not->toContain($normal['id']);

    $summary = $this->actingAs($owner)->getJson('/api/operations/review-summary')->assertOk()->json('data');
    expect($summary)->toBe(['pending' => 1, 'price_mismatch' => 1, 'stock_conflict' => 1, 'can_review' => true]);
});

test('valider : la vente reste comptée et le stock ne bouge pas ; elle sort de la liste « à valider »', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10);
    $sale = reviewSync($this, $owner, $article, 3, '2026-11-20T09:00:00Z');

    $this->actingAs($owner)->postJson("/api/operations/{$sale['id']}/validate")->assertOk()
        ->assertJsonPath('data.review_status', 'validated');

    $stored = Operation::find($sale['id']);
    expect($stored->reviewed_by_user_id)->toBe($owner->id);
    expect($stored->reviewed_at)->not->toBeNull();
    expect($article->fresh()->remaining_quantity)->toBe(7);
    expect($this->actingAs($owner)->getJson('/api/operations?review_status=pending')->json('data'))->toBe([]);
    expect(DB::table('activity_logs')->where('action', 'operation.review_validated')->count())->toBe(1);
});

test('annuler avec raison : stock remis, vente retirée des totaux (ventes, solde, courbe, valeur du stock), décision notée', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10, 5000);
    $kept = reviewSync($this, $owner, $article, 2, '2026-12-01T08:00:00Z');
    $sale = reviewSync($this, $owner, $article, 3, '2026-11-20T09:00:00Z');

    $salesTotal = fn () => (float) Transaction::where('user_id', $owner->id)->where('type', 'sale')->sum('amount');
    expect($article->fresh()->remaining_quantity)->toBe(5);
    expect($salesTotal())->toBe(25000.0);
    expect((float) $owner->fresh()->total_stock_value)->toBe(25000.0);

    $this->actingAs($owner)->postJson("/api/operations/{$sale['id']}/cancel", ['reason' => 'Vente saisie deux fois'])->assertOk();

    // Stock remis.
    expect($article->fresh()->remaining_quantity)->toBe(8);
    // Retirée des totaux : ventes (KPI), valeur du stock (requête SQL corrigée).
    expect($salesTotal())->toBe(10000.0);
    expect((float) $owner->fresh()->total_stock_value)->toBe(40000.0);
    expect($owner->fresh()->total_remaining_quantity)->toBe(8);
    // Plus dans les listes ; la décision et la raison sont gardées.
    expect(collect($this->actingAs($owner)->getJson('/api/operations')->json('data'))->pluck('id')->all())->toBe([$kept['id']]);
    $stored = Operation::withTrashed()->find($sale['id']);
    expect($stored->trashed())->toBeTrue();
    expect($stored->review_status)->toBe('cancelled');
    expect($stored->review_note)->toBe('Vente saisie deux fois');
    expect($stored->reviewed_by_user_id)->toBe($owner->id);
    expect(Transaction::withTrashed()->where('operation_id', $sale['id'])->whereNull('deleted_at')->count())->toBe(0);
    expect(DB::table('activity_logs')->where('action', 'operation.review_cancelled')->count())->toBe(1);
    expect($this->actingAs($owner)->getJson('/api/operations/review-summary')->json('data.pending'))->toBe(0);
});

test('annuler : retirée aussi de la courbe du tableau de bord (GET /api/analytics/trends)', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10, 5000);
    $sale = reviewSync($this, $owner, $article, 3, '2026-11-20T09:00:00Z');
    $wallet = fn () => collect($this->actingAs($owner)->getJson('/api/analytics/trends?period=30&type=both')->assertOk()->json('data.wallet'))->last()['amount'] ?? 0;

    expect((float) $wallet())->toBe(15000.0);
    $this->actingAs($owner)->postJson("/api/operations/{$sale['id']}/cancel", ['reason' => 'Erreur de caisse'])->assertOk();
    expect((float) $wallet())->toBe(0.0);
})->skip(fn () => config('database.default') !== 'pgsql', 'Courbe en SQL PostgreSQL (fenêtres) : PostgreSQL uniquement.');

test('annulation défaite (restaurer) : la vente redevient « à valider » et le stock repart', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10);
    $sale = reviewSync($this, $owner, $article, 3, '2026-11-20T09:00:00Z');
    $this->actingAs($owner)->postJson("/api/operations/{$sale['id']}/cancel", ['reason' => 'Doublon supposé'])->assertOk();

    $this->actingAs($owner)->postJson("/api/operations/{$sale['id']}/restore")->assertOk();

    $stored = Operation::find($sale['id']);
    expect($stored->review_status)->toBe('pending');
    expect($stored->review_note)->toBeNull();
    expect($article->fresh()->remaining_quantity)->toBe(7);
});

test('raison obligatoire (3 caractères minimum) ; vente non « à valider » → 409 ; autre compte → 404', function () {
    $owner = reviewOwner();
    $other = reviewOwner();
    $article = reviewArticle($owner);
    $pending = reviewSync($this, $owner, $article, 1, '2026-11-20T09:00:00Z');
    $normal = reviewSync($this, $owner, $article, 1, '2026-12-01T09:00:00Z');

    $this->actingAs($owner)->postJson("/api/operations/{$pending['id']}/cancel", [])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/operations/{$pending['id']}/cancel", ['reason' => 'ok'])->assertStatus(422);
    $this->actingAs($owner)->postJson("/api/operations/{$normal['id']}/validate")->assertStatus(409)->assertJsonPath('code', 'NOT_PENDING_REVIEW');
    $this->actingAs($owner)->postJson("/api/operations/{$normal['id']}/cancel", ['reason' => 'Pas à valider'])->assertStatus(409);
    $this->actingAs($other)->postJson("/api/operations/{$pending['id']}/validate")->assertStatus(404);

    expect(Operation::find($pending['id'])->review_status)->toBe('pending');
});

test('réservé au propriétaire : un manager voit les compteurs mais ne peut ni valider ni annuler', function () {
    $owner = reviewOwner();
    $manager = reviewManager($owner);
    $sale = reviewSync($this, $owner, reviewArticle($owner), 1, '2026-11-20T09:00:00Z');

    $summary = $this->actingAs($manager)->getJson('/api/operations/review-summary')->assertOk()->json('data');
    expect($summary['pending'])->toBe(1);
    expect($summary['can_review'])->toBeFalse();
    $this->actingAs($manager)->postJson("/api/operations/{$sale['id']}/validate")->assertStatus(403);
    $this->actingAs($manager)->postJson("/api/operations/{$sale['id']}/cancel", ['reason' => 'Essai'])->assertStatus(403);
});

test('correction : une vente supprimée depuis le web ne compte plus dans la valeur du stock ni les stocks faibles', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10, 1000);
    $sale = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/operations', [
        'type' => 'sale', 'payment_method' => 'wave',
        'lines' => [['article_id' => $article->id, 'quantity' => 9, 'unit_price' => 1000]],
    ])->assertStatus(201)->json('data');

    expect((float) $owner->fresh()->total_stock_value)->toBe(1000.0);
    expect($owner->fresh()->total_low_stock)->toBe(1);

    $this->actingAs($owner)->deleteJson("/api/operations/{$sale['id']}")->assertOk();

    expect((float) $owner->fresh()->total_stock_value)->toBe(10000.0);
    expect($owner->fresh()->total_low_stock)->toBe(0);
});

test('GET /api/transactions : chaque ligne porte l’état de son opération (null pour une vente ordinaire)', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 1);
    $offline = reviewSync($this, $owner, $article, 3, '2026-11-20T09:00:00Z', price: 4500);
    $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/operations', [
        'type' => 'sale', 'payment_method' => 'wave',
        'lines' => [['article_id' => reviewArticle($owner)->id, 'quantity' => 1, 'unit_price' => 5000]],
    ])->assertStatus(201);

    $rows = collect($this->actingAs($owner)->getJson('/api/transactions')->assertOk()->json('data'));
    $offlineRow = $rows->firstWhere('operation_id', $offline['id']);
    $webRow = $rows->firstWhere('operation_id', '!=', $offline['id']);

    expect($offlineRow['operation_review'])->toMatchArray([
        'review_status' => 'pending', 'review_reason' => 'too_old', 'price_mismatch' => true, 'stock_conflict' => true,
    ]);
    expect($offlineRow['operation_review']['offline_code'])->toStartWith('H-TEL1-');
    expect($webRow['operation_review'])->toBeNull();
});

test('vente hors ligne : ses lignes sont datées du jour réel de la vente (Portefeuille, analyses), pas du jour de la synchro', function () {
    $owner = reviewOwner();
    $article = reviewArticle($owner, 10);
    $sale = reviewSync($this, $owner, $article, 2, '2026-11-20T15:30:00Z');

    $line = Transaction::where('operation_id', $sale['id'])->sole();
    expect($line->created_at->toIso8601ZuluString())->toBe('2026-11-20T15:30:00Z');
    // Modifiée à la réception : la synchro des changements (D4) la voit.
    expect($line->updated_at->toIso8601ZuluString())->toBe('2026-12-01T10:00:00Z');

    // Le Portefeuille la range au 20 novembre, comme son code.
    $row = collect($this->actingAs($owner)->getJson('/api/transactions')->json('data'))->firstWhere('operation_id', $sale['id']);
    expect($row['created_at'])->toStartWith('2026-11-20');
    expect($sale['code'])->toBe('V-261120-0001');

    // Une vente en ligne (web) reste datée de son enregistrement.
    $web = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/operations', [
        'type' => 'sale', 'payment_method' => 'wave', 'occurred_at' => '2026-11-25T09:00:00Z',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ])->assertStatus(201)->json('data');
    expect(Transaction::where('operation_id', $web['id'])->sole()->created_at->toIso8601ZuluString())->toBe('2026-12-01T10:00:00Z');
});

test('vente « à valider » : notification au propriétaire et aux managers, lien vers « Ventes à valider »', function () {
    $owner = reviewOwner();
    $manager = reviewManager($owner);
    $article = reviewArticle($owner, 5);
    reviewSync($this, $owner, $article, 1, '2026-11-20T09:00:00Z');   // plus de 7 jours : à valider
    reviewSync($this, $owner, $article, 1, '2026-12-01T09:00:00Z');   // récente : rien

    $mine = $this->actingAs($owner)->getJson('/api/notifications')->assertOk()->json('data.notifications');
    $review = collect($mine)->where('title', 'Vente à valider')->values();
    expect($review)->toHaveCount(1);
    expect($review[0]['action_url'])->toBe('/wallet/review');

    $seen = $this->actingAs($manager)->getJson('/api/notifications')->assertOk()->json('data.notifications');
    expect(collect($seen)->where('title', 'Vente à valider'))->toHaveCount(1);
});
