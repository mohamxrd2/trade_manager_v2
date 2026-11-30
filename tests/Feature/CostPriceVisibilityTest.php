<?php

use App\Models\Article;
use App\Models\MemberPermission;
use App\Models\User;
use App\Models\Variation;
use App\Services\ArticleStockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/sync-changes-schema.php';

/*
|--------------------------------------------------------------------------
| fix/hide-cost-price — le prix d'achat (variations.cost_price) n'est visible
| et modifiable qu'avec la permission stock.costs : propriétaire, manager,
| gestionnaire de stock et comptable par défaut, pas le caissier ; réglable
| membre par membre. Masqué partout (routes web, variations imbriquées,
| synchro de l'app) ; une modification sans ce champ ne l'efface plus.
| (Aucune marge ni valeur de stock n'est calculée à partir de lui : la valeur
| du stock et la marge nette utilisent le prix de vente et les dépenses.)
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createSyncChangesTestSchema();
});

function costOwner(): User
{
    return User::create([
        'first_name' => 'Awa', 'last_name' => 'Koné', 'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test', 'password' => 'irrelevant',
    ]);
}

function costMember(User $owner, string $role): User
{
    return User::create([
        'account_id' => $owner->id, 'role' => $role, 'first_name' => ucfirst($role), 'last_name' => 'Test',
        'username' => $role . '_' . Str::random(6), 'password' => 'irrelevant',
    ]);
}

/** @return array{0: Article, 1: Variation} */
function costRobe(User $owner): array
{
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $variation = Variation::create(['article_id' => $article->id, 'name' => 'M', 'quantity' => 5, 'price' => 12000, 'cost_price' => 7000]);
    ArticleStockService::syncVariableTotals($article);

    return [$article, $variation];
}

/** Toutes les réponses qui exposent une variation, vues par $viewer. */
function costResponses($test, User $viewer, Article $article, Variation $variation): array
{
    return [
        'GET /api/articles' => $test->actingAs($viewer)->getJson('/api/articles')->json('data.0.variations.0'),
        'GET /api/articles/{id}' => $test->actingAs($viewer)->getJson("/api/articles/{$article->id}")->json('data.variations.0'),
        'GET /api/variations' => $test->actingAs($viewer)->getJson("/api/variations?article_id={$article->id}")->json('data.0'),
        'GET /api/variations/{id}' => $test->actingAs($viewer)->getJson("/api/variations/{$variation->id}")->json('data'),
        'GET /api/sync/changes' => $test->actingAs($viewer)->getJson('/api/sync/changes')->json('data.variations.0'),
    ];
}

test('prix d’achat visible ou masqué selon le rôle, sur toutes les routes et dans la synchro', function (?string $role, bool $sees) {
    $owner = costOwner();
    $viewer = $role === null ? $owner : costMember($owner, $role);
    [$article, $variation] = costRobe($owner);

    foreach (costResponses($this, $viewer, $article, $variation) as $route => $payload) {
        expect($payload)->toBeArray("{$route} : variation attendue");
        expect(array_key_exists('cost_price', $payload))->toBe($sees, "{$route} : cost_price " . ($sees ? 'visible' : 'masqué'));
        if ($sees) {
            expect((float) $payload['cost_price'])->toBe(7000.0);
        }
        // Le reste de la fiche est inchangé (prix de vente, stock).
        expect((float) $payload['price'])->toBe(12000.0);
        expect($payload['remaining_quantity'])->toBe(5);
    }
})->with([
    'propriétaire' => [null, true],
    'manager' => ['manager', true],
    'gestionnaire de stock' => ['stock_manager', true],
    'caissier' => ['cashier', false],
]);

test('comptable : stock.costs par défaut (sans accès aux fiches articles, comme avant)', function () {
    $owner = costOwner();
    $accountant = costMember($owner, 'accountant');

    expect($accountant->can('stock.costs'))->toBeTrue();
    expect($accountant->can('stock.view'))->toBeFalse();
    $this->actingAs($accountant)->getJson('/api/articles')->assertStatus(403);
});

test('permission personnalisée : accordée à un caissier → visible ; retirée à un gestionnaire de stock → masquée', function () {
    $owner = costOwner();
    $cashier = costMember($owner, 'cashier');
    $stock = costMember($owner, 'stock_manager');
    [$article, $variation] = costRobe($owner);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'stock.costs', 'granted' => true]);
    MemberPermission::create(['user_id' => $stock->id, 'permission' => 'stock.costs', 'granted' => false]);

    foreach (costResponses($this, $cashier, $article, $variation) as $route => $payload) {
        expect(array_key_exists('cost_price', $payload))->toBeTrue("{$route} (caissier avec stock.costs)");
    }
    foreach (costResponses($this, $stock, $article, $variation) as $route => $payload) {
        expect(array_key_exists('cost_price', $payload))->toBeFalse("{$route} (gestionnaire sans stock.costs)");
    }
});

test('rôles par défaut (GET /api/team/roles) : stock.costs pour manager, gestionnaire de stock, comptable — pas pour le caissier', function () {
    expect(App\Support\Permissions::defaultsForRole('manager'))->toContain('stock.costs');
    expect(App\Support\Permissions::defaultsForRole('stock_manager'))->toContain('stock.costs');
    expect(App\Support\Permissions::defaultsForRole('accountant'))->toContain('stock.costs');
    expect(App\Support\Permissions::defaultsForRole('cashier'))->not->toContain('stock.costs');
    expect(App\Support\Permissions::ALL)->toContain('stock.costs');
});

test('écriture : sans stock.costs, le prix d’achat envoyé est ignoré (création et modification)', function () {
    $owner = costOwner();
    $stock = costMember($owner, 'stock_manager');
    MemberPermission::create(['user_id' => $stock->id, 'permission' => 'stock.costs', 'granted' => false]);
    [$article, $variation] = costRobe($owner);

    $this->actingAs($stock)->putJson("/api/variations/{$variation->id}", ['name' => 'M', 'quantity' => 6, 'price' => 12500, 'cost_price' => 1])->assertOk();
    expect((float) $variation->fresh()->cost_price)->toBe(7000.0);
    expect($variation->fresh()->quantity)->toBe(6);

    $created = $this->actingAs($stock)->postJson('/api/variations', ['article_id' => $article->id, 'name' => 'L', 'quantity' => 2, 'price' => 12000, 'cost_price' => 6500])->assertStatus(201);
    expect(Variation::find($created->json('data.id'))->cost_price)->toBeNull();
});

test('modification SANS le champ (cas du web et d’un caissier) : le prix d’achat n’est plus effacé', function (?string $role) {
    $owner = costOwner();
    $editor = $role === null ? $owner : costMember($owner, $role);
    if ($role === 'cashier') {
        MemberPermission::create(['user_id' => $editor->id, 'permission' => 'stock.edit', 'granted' => true]);
    }
    [, $variation] = costRobe($owner);

    $this->actingAs($editor)->putJson("/api/variations/{$variation->id}", ['name' => 'M', 'quantity' => 8, 'price' => 13000])->assertOk();

    expect((float) $variation->fresh()->cost_price)->toBe(7000.0);
    expect((float) $variation->fresh()->price)->toBe(13000.0);
})->with([
    'propriétaire' => [null],
    'caissier autorisé à modifier' => ['cashier'],
]);

test('avec stock.costs : le prix d’achat se modifie et s’efface explicitement (null)', function () {
    $owner = costOwner();
    [, $variation] = costRobe($owner);

    $this->actingAs($owner)->putJson("/api/variations/{$variation->id}", ['name' => 'M', 'quantity' => 5, 'price' => 12000, 'cost_price' => 7500])->assertOk();
    expect((float) $variation->fresh()->cost_price)->toBe(7500.0);

    $this->actingAs($owner)->putJson("/api/variations/{$variation->id}", ['name' => 'M', 'quantity' => 5, 'price' => 12000, 'cost_price' => null])->assertOk();
    expect($variation->fresh()->cost_price)->toBeNull();
});

test('création d’un article variable avec ses variations : prix d’achat ignoré sans stock.costs', function () {
    $owner = costOwner();
    $stock = costMember($owner, 'stock_manager');
    MemberPermission::create(['user_id' => $stock->id, 'permission' => 'stock.costs', 'granted' => false]);

    $this->actingAs($stock)->postJson('/api/articles', [
        'name' => 'Pagne', 'type' => 'variable',
        'variations' => [['name' => '6 yards', 'quantity' => 3, 'price' => 15000, 'cost_price' => 9000]],
    ])->assertStatus(201);

    expect(Variation::where('name', '6 yards')->sole()->cost_price)->toBeNull();
});

test('synchro : gagner ou perdre stock.costs déclenche une synchro complète (reset)', function () {
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
    $owner = costOwner();
    $cashier = costMember($owner, 'cashier');
    costRobe($owner);

    $cursor = $this->actingAs($cashier)->getJson('/api/sync/changes')->json('data.next_cursor');
    $grant = MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'stock.costs', 'granted' => true]);

    $page = $this->actingAs($cashier)->getJson('/api/sync/changes?cursor=' . $cursor)->assertOk()->json('data');
    expect($page['reset'])->toBeTrue();
    expect($page['scopes'])->toContain('costs');
    expect(array_key_exists('cost_price', $page['variations'][0]))->toBeTrue();

    $grant->delete();
    $again = $this->actingAs($cashier)->getJson('/api/sync/changes?cursor=' . $page['next_cursor'])->assertOk()->json('data');
    expect($again['reset'])->toBeTrue();
    expect(array_key_exists('cost_price', $again['variations'][0]))->toBeFalse();
});

test('sans utilisateur connecté (console, tâche planifiée) : masqué par défaut', function () {
    $owner = costOwner();
    [, $variation] = costRobe($owner);

    expect($variation->fresh()->toArray())->not->toHaveKey('cost_price');
    // La valeur reste en base.
    expect((float) $variation->fresh()->cost_price)->toBe(7000.0);
});
