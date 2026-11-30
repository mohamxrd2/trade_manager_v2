<?php

use App\Models\Article;
use App\Models\MemberPermission;
use App\Models\Operation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/offline-schema.php';

/*
|--------------------------------------------------------------------------
| fix/sync-original-author — une vente faite hors ligne par un caissier,
| envoyée plus tard par un AUTRE utilisateur du même compte (appareil
| déconnecté, session expirée, puis reconnexion d'un collègue sur le
| téléphone), reste au nom de son auteur réel : sa caisse du jour, « mes
| ventes ». Jamais un utilisateur d'un autre compte.
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createOfflineFieldsTestSchema();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
});

function authorOwner(): User
{
    return User::create([
        'first_name' => 'Awa', 'last_name' => 'Koné', 'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test', 'password' => 'irrelevant',
    ]);
}

function authorMember(User $owner, string $role = 'cashier'): User
{
    return User::create([
        'account_id' => $owner->id, 'role' => $role, 'first_name' => 'Fatou', 'last_name' => 'Diallo',
        'username' => $role . '_' . Str::random(6), 'password' => 'irrelevant',
    ]);
}

function authorSale(Article $article, ?string $authorId, string $code = 'H-TEL1-0001'): array
{
    return [
        'kind' => 'operation',
        'idempotency_key' => (string) Str::uuid(),
        'data' => array_filter([
            'id' => (string) Str::uuid(),
            'type' => 'sale',
            'payment_method' => 'especes',
            'offline_code' => $code,
            'occurred_at' => '2026-12-01T08:00:00Z',
            'author_id' => $authorId,
            'lines' => [['article_id' => $article->id, 'name' => $article->name, 'quantity' => 1, 'unit_price' => 5000]],
        ], fn ($v) => $v !== null),
    ];
}

function authorArticle(User $owner): Article
{
    return Article::create(['user_id' => $owner->id, 'name' => 'Savon', 'sale_price' => 5000, 'quantity' => 10, 'type' => 'simple']);
}

test('vente du caissier envoyée par le propriétaire : l’auteur reste le caissier', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('created');
    expect(Operation::find($result['id'])->created_by_user_id)->toBe($cashier->id);
});

test('vente d’un caissier envoyée par un autre membre du même compte : auteur d’origine gardé', function () {
    $owner = authorOwner();
    $fatou = authorMember($owner);
    $koffi = authorMember($owner, 'manager');
    $article = authorArticle($owner);

    $result = $this->actingAs($koffi)->postJson('/api/sync/operations', ['items' => [authorSale($article, $fatou->id)]])
        ->assertOk()->json('data.results.0');

    expect(Operation::find($result['id'])->created_by_user_id)->toBe($fatou->id);
});

test('le caissier retrouve sa vente (ventes « à moi ») après l’envoi par un collègue', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $article = authorArticle($owner);
    $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])->assertOk();

    $mine = $this->actingAs($cashier)->getJson('/api/operations?q=H-TEL1-0001')->assertOk()->json('data');
    expect($mine)->toHaveCount(1);
});

test('auteur d’un AUTRE compte : ignoré, la vente est au nom de l’utilisateur du jeton', function () {
    $owner = authorOwner();
    $stranger = authorMember(authorOwner());
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $stranger->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('created');
    expect(Operation::find($result['id'])->created_by_user_id)->toBe($owner->id);
});

test('vendeur qui a perdu la permission depuis : reste l’auteur, vente acceptée « à valider » (permission retirée)', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'sales.create', 'granted' => false]);
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('pending_review');
    expect($result['review_reason'])->toBe('seller_permission_revoked');
    $operation = Operation::find($result['id']);
    expect($operation->created_by_user_id)->toBe($cashier->id);
    expect($operation->review_status)->toBe(Operation::REVIEW_PENDING);
});

test('vendeur suspendu depuis : reste l’auteur, vente acceptée « à valider » (vendeur suspendu)', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $cashier->forceFill(['status' => 'suspended'])->save();
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('pending_review');
    expect($result['review_reason'])->toBe('seller_suspended');
    expect(Operation::find($result['id'])->created_by_user_id)->toBe($cashier->id);
});

test('suspendu ET sans permission : une seule raison, « vendeur suspendu »', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $cashier->forceFill(['status' => 'suspended'])->save();
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'sales.create', 'granted' => false]);
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['review_reason'])->toBe('seller_suspended');
});

test('vendeur sans permission ET vente de plus de 7 jours : les deux raisons', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'sales.create', 'granted' => false]);
    $article = authorArticle($owner);
    $item = authorSale($article, $cashier->id);
    $item['data']['occurred_at'] = '2026-11-20T08:00:00Z';

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [$item]])->assertOk()->json('data.results.0');

    expect(explode(',', $result['review_reason']))->toEqualCanonicalizing(['too_old', 'seller_permission_revoked']);
});

test('vendeur actif avec la permission : vente normale, rien « à valider »', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('created');
    expect(Operation::find($result['id'])->review_status)->toBeNull();
});

test('l’expéditeur doit toujours avoir le droit : un membre suspendu ne peut pas synchroniser', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $sender = authorMember($owner);
    $sender->forceFill(['status' => 'suspended'])->save();
    $article = authorArticle($owner);

    $this->actingAs($sender)->postJson('/api/sync/operations', ['items' => [authorSale($article, $cashier->id)]])
        ->assertStatus(403);
    expect(Operation::count())->toBe(0);
});

test('auteur inconnu ou mal formé : au nom de l’utilisateur du jeton, jamais d’erreur', function (string $authorId) {
    $owner = authorOwner();
    $article = authorArticle($owner);

    $result = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => [authorSale($article, $authorId)]])
        ->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('created');
    expect(Operation::find($result['id'])->created_by_user_id)->toBe($owner->id);
})->with([
    'inconnu' => fn () => (string) Str::uuid(),
    'pas un UUID' => 'robert',
]);

test('le caissier ne peut pas se servir de author_id pour monter en droits : sa propre permission reste vérifiée', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'sales.create', 'granted' => false]);
    $article = authorArticle($owner);

    $result = $this->actingAs($cashier)->postJson('/api/sync/operations', ['items' => [authorSale($article, $owner->id)]])
        ->assertOk()->json('data.results.0');

    expect($result)->toMatchArray(['status' => 'rejected', 'reason' => 'forbidden']);
    expect(Operation::count())->toBe(0);
});

test('lot rejoué : « duplicate », l’auteur ne change pas', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $article = authorArticle($owner);
    $items = [authorSale($article, $cashier->id)];

    $first = $this->actingAs($owner)->postJson('/api/sync/operations', ['items' => $items])->assertOk()->json('data.results.0');
    $second = $this->actingAs($cashier)->postJson('/api/sync/operations', ['items' => $items])->assertOk()->json('data.results.0');

    expect($second['status'])->toBe('duplicate');
    expect(Operation::find($first['id'])->created_by_user_id)->toBe($cashier->id);
});

test('route unitaire POST /api/operations : author_id ignoré (le web ne l’envoie jamais)', function () {
    $owner = authorOwner();
    $cashier = authorMember($owner);
    $article = authorArticle($owner);
    $body = authorSale($article, $cashier->id)['data'];
    unset($body['offline_code']);

    $id = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/operations', $body)->assertCreated()->json('data.id');

    expect(Operation::find($id)->created_by_user_id)->toBe($owner->id);
});
