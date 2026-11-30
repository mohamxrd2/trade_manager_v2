<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\MemberPermission;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Variation;
use App\Services\ArticleStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/offline-schema.php';

/*
|--------------------------------------------------------------------------
| feat/sync-changes (étape D4) — GET /api/sync/changes et GET /api/sync/stock.
|
| Tout ce qui a changé depuis le dernier passage (articles, variations,
| prix, stock, codes-barres, images, clients, entreprise, ticket, réglages,
| membres et permissions), suppressions comprises, paginé, avec un curseur
| sans trou (même seconde, modifications pendant la pagination, transaction
| validée en retard). Mêmes permissions et mêmes représentations que le web.
|--------------------------------------------------------------------------
*/

function createSyncChangesTestSchema(): void
{
    createOfflineFieldsTestSchema();

    foreach (['collaborators', 'receipt_settings', 'companies'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::table('user_settings', function (Blueprint $table) {
        $table->boolean('notify_invoice_paid')->default(true);
        $table->boolean('notify_invoice_overdue')->default(true);
        $table->boolean('notify_team_joined')->default(true);
    });

    Schema::table('articles', function (Blueprint $table) {
        $table->string('barcode')->nullable();
        $table->string('image')->nullable();
        $table->uuid('image_media_id')->nullable();
    });

    Schema::table('variations', function (Blueprint $table) {
        $table->string('barcode')->nullable();
        $table->string('image')->nullable();
        $table->uuid('image_media_id')->nullable();
    });

    Schema::create('companies', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('name');
        $table->string('sector')->nullable();
        $table->string('headquarters')->nullable();
        $table->string('email')->nullable();
        $table->string('legal_status')->nullable();
        $table->string('bank_account_number')->nullable();
        $table->string('logo')->nullable();
        $table->uuid('logo_media_id')->nullable();
        $table->string('phone')->nullable();
        $table->string('tax_id')->nullable();
        $table->string('code')->nullable();
        $table->timestamps();
    });

    Schema::create('receipt_settings', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('width')->default('58mm');
        $table->boolean('show_logo')->default(true);
        $table->boolean('show_address')->default(true);
        $table->boolean('show_phone')->default(true);
        $table->boolean('show_tax_id')->default(true);
        $table->string('footer_message')->nullable();
        $table->boolean('show_qr')->default(true);
        $table->boolean('show_waelly_mention')->default(true);
        $table->boolean('auto_print')->default(false);
        $table->timestamps();
    });

    Schema::create('collaborators', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('user_id_member')->nullable();
        $table->string('name');
        $table->string('phone')->nullable();
        $table->decimal('part', 5, 2)->default(0);
        $table->string('image')->nullable();
        $table->timestamps();
    });

    $migration = require database_path('migrations/2026_11_30_100000_add_sync_updated_at_index_to_transactions_table.php');
    $migration->up();
}

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createSyncChangesTestSchema();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
});

function changesOwner(): User
{
    $owner = User::create([
        'first_name' => 'Awa',
        'last_name' => 'Koné',
        'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test',
        'password' => 'irrelevant',
    ]);
    DB::table('companies')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $owner->id, 'name' => 'Boutique Awa',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $owner;
}

function changesMember(User $owner, string $role): User
{
    return User::create([
        'account_id' => $owner->id,
        'role' => $role,
        'first_name' => ucfirst($role),
        'last_name' => 'Test',
        'username' => $role . '_' . Str::random(6),
        'password' => 'irrelevant',
    ]);
}

function changesArticle(User $owner, string $name = 'Savon', int $quantity = 10, float $price = 500): Article
{
    return Article::create(['user_id' => $owner->id, 'name' => $name, 'sale_price' => $price, 'quantity' => $quantity, 'type' => 'simple']);
}

function changesSell(User $owner, Article $article, int $quantity, ?Variation $variation = null): Transaction
{
    return Transaction::create([
        'user_id' => $owner->id, 'article_id' => $article->id, 'variable_id' => $variation?->id,
        'name' => $article->name, 'quantity' => $quantity, 'amount' => 1000, 'sale_price' => 500, 'type' => 'sale',
    ]);
}

/** Toutes les pages d'une passe, à partir d'un curseur. */
function changesPass($test, User $user, ?string $cursor = null, int $limit = 200): array
{
    $pages = [];
    do {
        $query = http_build_query(array_filter(['cursor' => $cursor, 'limit' => $limit]));
        $page = $test->actingAs($user)->getJson('/api/sync/changes?' . $query)->assertOk()->json('data');
        $pages[] = $page;
        $cursor = $page['next_cursor'];
    } while ($page['has_more']);

    return ['pages' => $pages, 'cursor' => $cursor];
}

function changesIds(array $pass, string $section): array
{
    return collect($pass['pages'])->flatMap(fn ($p) => collect($p[$section] ?? [])->pluck('id'))->all();
}

/*
| Synchro complète, puis incrémentale
*/
test('premier passage : synchro complète (reset) — catalogue, clients, entreprise, ticket, réglages, moi, moyens de paiement', function () {
    $owner = changesOwner();
    $simple = changesArticle($owner, 'Savon', 10);
    $robe = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $m = Variation::create(['article_id' => $robe->id, 'name' => 'M', 'quantity' => 4, 'price' => 9000, 'barcode' => '2000000000017']);
    $archived = Variation::create(['article_id' => $robe->id, 'name' => 'XL', 'quantity' => 1, 'price' => 9000]);
    $archived->delete();
    ArticleStockService::syncVariableTotals($robe);
    $client = Client::create(['user_id' => $owner->id, 'name' => 'Mariam']);
    changesSell($owner, $simple, 3);

    $page = $this->actingAs($owner)->getJson('/api/sync/changes')->assertOk()->json('data');

    expect($page['reset'])->toBeTrue();
    expect($page['has_more'])->toBeFalse();
    expect(collect($page['articles'])->pluck('id')->sort()->values()->all())->toBe(collect([$simple->id, $robe->id])->sort()->values()->all());
    expect(collect($page['articles'])->firstWhere('id', $simple->id)['remaining_quantity'])->toBe(7);
    expect(collect($page['variations'])->pluck('id')->all())->toBe([$m->id]);
    expect($page['variations'][0]['barcode'])->toBe('2000000000017');
    expect(collect($page['clients'])->pluck('id')->all())->toBe([$client->id]);
    expect($page['deleted'])->toBe([]);
    expect($page['company']['name'])->toBe('Boutique Awa');
    expect($page['receipt_settings']['width'])->toBe('58mm');
    expect($page['user_settings']['currency'])->toBe('FCFA');
    expect($page['me']['id'])->toBe($owner->id);
    expect($page['payment_methods'])->toContain('especes', 'wave');
    expect($page['next_cursor'])->toBeString();
});

test('passage suivant : seulement ce qui a changé — prix, nouveau client, suppression, stock après une vente', function () {
    $owner = changesOwner();
    $savon = changesArticle($owner, 'Savon', 10, 500);
    $huile = changesArticle($owner, 'Huile', 10, 2000);
    $riz = changesArticle($owner, 'Riz', 10, 6500);
    $old = Client::create(['user_id' => $owner->id, 'name' => 'Ancien']);
    // Première passe une minute plus tard : hors de la fenêtre de recouvrement
    // de 10 s (sinon ces éléments seraient renvoyés une fois de plus, sans effet).
    $this->travelTo(Carbon::parse('2026-12-01T10:01:00Z'));
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $savon->update(['sale_price' => 550]);
    $new = Client::create(['user_id' => $owner->id, 'name' => 'Nouveau']);
    $huile->delete();
    changesSell($owner, $riz, 4);

    $second = changesPass($this, $owner, $first['cursor']);
    $page = $second['pages'][0];

    expect($page['reset'])->toBeFalse();
    expect(changesIds($second, 'articles'))->toBe([$savon->id]);
    expect((float) $page['articles'][0]['sale_price'])->toBe(550.0);
    expect(changesIds($second, 'clients'))->toBe([$new->id]);
    expect($page['deleted'])->toHaveCount(1);
    expect($page['deleted'][0])->toMatchArray(['type' => 'article', 'id' => $huile->id]);
    expect($page['stock'])->toBe([['article_id' => $riz->id, 'variation_id' => null, 'remaining_quantity' => 6]]);
    expect(changesIds($second, 'clients'))->not->toContain($old->id);
});

test('vente supprimée puis restaurée : le stock revient dans les changements', function () {
    $owner = changesOwner();
    $riz = changesArticle($owner, 'Riz', 10);
    $sale = changesSell($owner, $riz, 4);
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $sale->delete();
    $second = changesPass($this, $owner, $first['cursor']);
    expect($second['pages'][0]['stock'])->toBe([['article_id' => $riz->id, 'variation_id' => null, 'remaining_quantity' => 10]]);

    $this->travelTo(Carbon::parse('2026-12-01T10:10:00Z'));
    $sale->restore();
    $third = changesPass($this, $owner, $second['cursor']);
    expect($third['pages'][0]['stock'])->toBe([['article_id' => $riz->id, 'variation_id' => null, 'remaining_quantity' => 6]]);
});

test('vente sur une variation : le stock de la variation est renvoyé', function () {
    $owner = changesOwner();
    $robe = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $m = Variation::create(['article_id' => $robe->id, 'name' => 'M', 'quantity' => 4, 'price' => 9000]);
    ArticleStockService::syncVariableTotals($robe);
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    changesSell($owner, $robe, 1, $m);

    $stock = changesPass($this, $owner, $first['cursor'])['pages'][0]['stock'];
    expect($stock)->toBe([['article_id' => $robe->id, 'variation_id' => $m->id, 'remaining_quantity' => 3]]);
});

/*
| Curseur fiable
*/
test('recouvrement de 10 s : un élément modifié juste avant la fin d’une passe est renvoyé une fois de plus (sans effet)', function () {
    $owner = changesOwner();
    $client = Client::create(['user_id' => $owner->id, 'name' => 'Mariam']);
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:00:05Z'));
    expect(changesIds(changesPass($this, $owner, $first['cursor']), 'clients'))->toBe([$client->id]);
});

test('pagination : 7 clients modifiés dans la MÊME seconde, pages de 2 — chacun reçu une fois, aucun trou', function () {
    $owner = changesOwner();
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $ids = collect(range(1, 7))->map(fn ($i) => Client::create(['user_id' => $owner->id, 'name' => "Client {$i}"])->id);

    $pass = changesPass($this, $owner, $first['cursor'], limit: 2);

    expect(count($pass['pages']))->toBe(4);
    expect(collect(changesIds($pass, 'clients'))->sort()->values()->all())->toBe($ids->sort()->values()->all());
    expect(collect(changesIds($pass, 'clients'))->duplicates()->all())->toBe([]);
});

test('pagination à travers les sections (articles puis clients puis suppressions), limite stricte par page', function () {
    $owner = changesOwner();
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $articles = collect(range(1, 3))->map(fn ($i) => changesArticle($owner, "A{$i}")->id);
    $clients = collect(range(1, 3))->map(fn ($i) => Client::create(['user_id' => $owner->id, 'name' => "C{$i}"])->id);
    $gone = Client::create(['user_id' => $owner->id, 'name' => 'Parti']);
    $gone->delete();

    $pass = changesPass($this, $owner, $first['cursor'], limit: 2);

    foreach ($pass['pages'] as $page) {
        $count = count($page['articles']) + count($page['variations']) + count($page['clients']) + count($page['deleted']);
        expect($count)->toBeLessThanOrEqual(2);
    }
    expect(collect(changesIds($pass, 'articles'))->sort()->values()->all())->toBe($articles->sort()->values()->all());
    expect(collect(changesIds($pass, 'clients'))->sort()->values()->all())->toBe($clients->sort()->values()->all());
    expect(collect($pass['pages'])->flatMap(fn ($p) => $p['deleted'])->pluck('id')->all())->toBe([$gone->id]);
});

test('modifié pendant la pagination : relu à la passe suivante', function () {
    $owner = changesOwner();
    $first = changesPass($this, $owner);

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $a = Client::create(['user_id' => $owner->id, 'name' => 'A']);
    $b = Client::create(['user_id' => $owner->id, 'name' => 'B']);

    $page1 = $this->actingAs($owner)->getJson('/api/sync/changes?' . http_build_query(['cursor' => $first['cursor'], 'limit' => 1]))->assertOk()->json('data');
    expect($page1['has_more'])->toBeTrue();
    $sentFirst = $page1['clients'][0]['id'];

    // Pendant la pagination, le client déjà envoyé est modifié.
    $this->travelTo(Carbon::parse('2026-12-01T10:05:30Z'));
    Client::find($sentFirst)->update(['name' => 'Modifié']);

    $rest = changesPass($this, $owner, $page1['next_cursor'], limit: 1);
    $next = changesPass($this, $owner, $rest['cursor']);

    expect(collect($next['pages'])->flatMap(fn ($p) => $p['clients'])->firstWhere('id', $sentFirst)['name'])->toBe('Modifié');
});

test('écriture validée en retard (date antérieure à la fin de la passe) : jamais perdue grâce au recouvrement de 10 s', function () {
    $owner = changesOwner();
    $first = changesPass($this, $owner);

    // Une transaction a écrit à 10:04:55 mais n'est validée qu'après la passe de 10:05:00.
    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $pass = changesPass($this, $owner, $first['cursor']);
    $late = Client::create(['user_id' => $owner->id, 'name' => 'En retard']);
    DB::table('clients')->where('id', $late->id)->update(['updated_at' => '2026-12-01 10:04:55', 'created_at' => '2026-12-01 10:04:55']);

    $this->travelTo(Carbon::parse('2026-12-01T10:06:00Z'));
    $next = changesPass($this, $owner, $pass['cursor']);

    expect(changesIds($next, 'clients'))->toContain($late->id);
});

test('curseur invalide → 422 INVALID_CURSOR ; curseur de plus de 90 jours → synchro complète', function () {
    $owner = changesOwner();

    $this->actingAs($owner)->getJson('/api/sync/changes?cursor=nimporte-quoi')->assertStatus(422)->assertJsonPath('code', 'INVALID_CURSOR');

    $old = changesPass($this, $owner)['cursor'];
    $this->travelTo(Carbon::parse('2027-03-15T10:00:00Z'));
    $page = $this->actingAs($owner)->getJson('/api/sync/changes?cursor=' . $old)->assertOk()->json('data');
    expect($page['reset'])->toBeTrue();
});

/*
| Permissions : un membre ne reçoit que ce qu'il peut voir sur le web
*/
test('sections selon le rôle : caissier, gestionnaire de stock, comptable, manager', function (string $role, array $scopes, bool $articles, bool $clients, bool $members) {
    $owner = changesOwner();
    $member = changesMember($owner, $role);
    changesArticle($owner);
    Client::create(['user_id' => $owner->id, 'name' => 'Mariam']);

    $page = $this->actingAs($member)->getJson('/api/sync/changes')->assertOk()->json('data');

    expect($page['scopes'])->toBe($scopes);
    expect($page['articles'] !== null)->toBe($articles);
    expect($page['variations'] !== null)->toBe($articles);
    expect($page['stock'] !== null)->toBe($articles);
    expect($page['clients'] !== null)->toBe($clients);
    expect(array_key_exists('members', $page))->toBe($members);
    if ($articles) {
        expect($page['articles'])->toHaveCount(1);
    }
    if ($clients) {
        expect($page['clients'])->toHaveCount(1);
    }
    // Moi, l'entreprise et les réglages : pour tout membre, comme sur le web.
    expect($page['me']['id'])->toBe($member->id);
    expect($page['company']['name'])->toBe('Boutique Awa');
})->with([
    'caissier' => ['cashier', ['articles', 'variations', 'stock', 'clients', 'deleted', 'settings'], true, true, false],
    'gestionnaire de stock' => ['stock_manager', ['articles', 'variations', 'stock', 'deleted', 'settings'], true, false, false],
    'comptable' => ['accountant', ['deleted', 'settings'], false, false, false],
    'manager' => ['manager', ['articles', 'variations', 'stock', 'clients', 'deleted', 'settings'], true, true, false],
]);

test('propriétaire : membres de l’équipe compris ; suppressions de membres seulement pour qui gère l’équipe', function () {
    $owner = changesOwner();
    $cashier = changesMember($owner, 'cashier');
    $leaving = changesMember($owner, 'cashier');
    $ownerCursor = changesPass($this, $owner)['cursor'];
    $cashierCursor = changesPass($this, $cashier)['cursor'];

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    $leaving->delete();

    $ownerPage = changesPass($this, $owner, $ownerCursor)['pages'][0];
    $cashierPage = changesPass($this, $cashier, $cashierCursor)['pages'][0];

    expect(collect($ownerPage['members'])->pluck('id')->all())->toContain($cashier->id);
    expect(collect($ownerPage['members'])->pluck('id')->all())->not->toContain($leaving->id);
    expect(collect($ownerPage['deleted'])->pluck('type')->all())->toBe(['member']);
    expect($cashierPage['deleted'])->toBe([]);
    expect($cashierPage)->not->toHaveKey('members');
});

test('stock_manager : les suppressions de clients ne lui sont pas transmises', function () {
    $owner = changesOwner();
    $stock = changesMember($owner, 'stock_manager');
    $cursor = changesPass($this, $stock)['cursor'];

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00Z'));
    Client::create(['user_id' => $owner->id, 'name' => 'X'])->delete();
    changesArticle($owner, 'Parti')->delete();

    $page = changesPass($this, $stock, $cursor)['pages'][0];
    expect(collect($page['deleted'])->pluck('type')->all())->toBe(['article']);
});

test('permission gagnée ou perdue : les sections changent → synchro complète (reset)', function () {
    $owner = changesOwner();
    $cashier = changesMember($owner, 'cashier');
    $cursor = changesPass($this, $cashier)['cursor'];

    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'clients.view', 'granted' => false]);

    $page = $this->actingAs($cashier)->getJson('/api/sync/changes?cursor=' . $cursor)->assertOk()->json('data');
    expect($page['reset'])->toBeTrue();
    expect($page['clients'])->toBeNull();
    // Les permissions effectives à jour sont renvoyées.
    expect($page['me']['permissions'])->not->toContain('clients.view');
});

test('un compte ne reçoit jamais les données d’un autre compte', function () {
    $a = changesOwner();
    $b = changesOwner();
    changesArticle($b, 'Article de B');
    Client::create(['user_id' => $b->id, 'name' => 'Client de B']);
    changesArticle($b, 'Supprimé de B')->delete();

    $page = $this->actingAs($a)->getJson('/api/sync/changes')->assertOk()->json('data');
    expect($page['articles'])->toBe([]);
    expect($page['clients'])->toBe([]);
    expect($page['company']['name'])->toBe('Boutique Awa');
    expect($page['company']['user_id'])->toBe($a->id);
});

/*
| Mêmes représentations que le web
*/
test('mêmes champs que les routes web : article (GET /api/articles), client (GET /api/clients), entreprise (GET /api/company)', function () {
    $owner = changesOwner();
    changesArticle($owner);
    Client::create(['user_id' => $owner->id, 'name' => 'Mariam']);

    $page = $this->actingAs($owner)->getJson('/api/sync/changes')->assertOk()->json('data');
    $webArticle = $this->actingAs($owner)->getJson('/api/articles')->assertOk()->json('data.0');
    $webClient = $this->actingAs($owner)->getJson('/api/clients')->assertOk()->json('data.clients.0');
    $webCompany = $this->actingAs($owner)->getJson('/api/company')->assertOk()->json('data');

    // L'article web embarque ses variations ; la synchro les envoie à part.
    expect(collect(array_keys($page['articles'][0]))->sort()->values()->all())
        ->toBe(collect(array_keys($webArticle))->reject(fn ($k) => $k === 'variations')->sort()->values()->all());
    expect(collect(array_keys($page['clients'][0]))->sort()->values()->all())->toBe(collect(array_keys($webClient))->sort()->values()->all());
    expect($page['company'])->toBe($webCompany);
});

/*
| GET /api/sync/stock
*/
test('stock complet : articles simples et variations non archivées, ventes supprimées exclues, autre compte exclu', function () {
    $owner = changesOwner();
    $other = changesOwner();
    $savon = changesArticle($owner, 'Savon', 10);
    $robe = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $m = Variation::create(['article_id' => $robe->id, 'name' => 'M', 'quantity' => 4, 'price' => 9000]);
    $xl = Variation::create(['article_id' => $robe->id, 'name' => 'XL', 'quantity' => 2, 'price' => 9000]);
    $xl->delete();
    ArticleStockService::syncVariableTotals($robe);
    changesSell($owner, $savon, 3);
    changesSell($owner, $savon, 5)->delete();
    changesSell($owner, $robe, 1, $m);
    changesArticle($other, 'Chez un autre', 50);

    $data = $this->actingAs($owner)->getJson('/api/sync/stock')->assertOk()->json('data');

    expect($data['as_of'])->toBe('2026-12-01T10:00:00Z');
    expect(collect($data['items'])->sortBy('article_id')->values()->all())->toBe(collect([
        ['article_id' => $savon->id, 'variation_id' => null, 'remaining_quantity' => 7],
        ['article_id' => $robe->id, 'variation_id' => $m->id, 'remaining_quantity' => 3],
    ])->sortBy('article_id')->values()->all());
    // Mêmes chiffres que les fiches du web.
    expect($savon->fresh()->remaining_quantity)->toBe(7);
    expect($m->fresh()->remaining_quantity)->toBe(3);
});

test('stock complet : refusé sans stock.view (comme la liste des articles)', function () {
    $owner = changesOwner();
    $accountant = changesMember($owner, 'accountant');

    $this->actingAs($accountant)->getJson('/api/sync/stock')->assertStatus(403);
    $this->actingAs($accountant)->getJson('/api/articles')->assertStatus(403);
});

/*
| Décision 7, sans jeton, migration
*/
test('app trop ancienne : changes et stock bloqués (426), l’envoi des ventes reste permis', function () {
    config(['mobile.min_app_version' => '1.4.0']);
    $owner = changesOwner();
    $old = ['X-App-Version' => '1.0.0'];

    $this->actingAs($owner)->withHeaders($old)->getJson('/api/sync/changes')->assertStatus(426);
    $this->actingAs($owner)->withHeaders($old)->getJson('/api/sync/stock')->assertStatus(426);
});

test('sans authentification → 401', function () {
    $this->getJson('/api/sync/changes')->assertStatus(401);
    $this->getJson('/api/sync/stock')->assertStatus(401);
});

test('migration D4 : index (user_id, updated_at, id) sur transactions, réversible', function () {
    expect(Schema::hasIndex('transactions', 'transactions_sync_updated_at_index'))->toBeTrue();

    $migration = require database_path('migrations/2026_11_30_100000_add_sync_updated_at_index_to_transactions_table.php');
    $migration->down();
    expect(Schema::hasIndex('transactions', 'transactions_sync_updated_at_index'))->toBeFalse();
    $migration->up();
    expect(Schema::hasIndex('transactions', 'transactions_sync_updated_at_index'))->toBeTrue();
});
