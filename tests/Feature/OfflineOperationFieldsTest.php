<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\Notification;
use App\Models\Operation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Variation;
use App\Services\ArticleStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| feat/offline-operation-fields (étape D1) — opérations et clients créés par
| le téléphone, éventuellement hors ligne puis synchronisés.
|
| A. Identifiant UUID choisi par le téléphone + clé d'idempotence : le même
|    envoi rend le même résultat, sans doublon.
| B. occurred_at borné : futur (au-delà de 5 min) ramené à la réception,
|    plus de 7 jours → « à valider », jamais rejeté.
| C. Code provisoire hors ligne conservé, unique, cherchable.
| D. Prix du téléphone gardé, écart catalogue signalé.
| E. Stock insuffisant hors ligne : accepté, stock négatif, alerte pour le
|    propriétaire et les managers seulement.
| F. Le web (sans ces champs) ne change pas.
|
| Le schéma est celui d'AVANT l'étape D1, puis les migrations D1 elles-mêmes
| sont appliquées : elles sont donc testées sur SQLite ET PostgreSQL.
|--------------------------------------------------------------------------
*/
const OFFLINE_D1_MIGRATIONS = [
    '2026_11_29_100000_add_offline_fields_to_operations_table.php',
    '2026_11_29_100100_add_offline_fields_to_transactions_table.php',
    '2026_11_29_100200_add_idempotency_key_to_clients_table.php',
    '2026_11_29_100300_add_audience_to_notifications_table.php',
    '2026_11_29_100400_add_original_item_ids_to_transactions_table.php',
];

function offlineD1Migrations(): array
{
    return array_map(fn ($file) => require database_path("migrations/{$file}"), OFFLINE_D1_MIGRATIONS);
}

function createOfflineFieldsTestSchema(): void
{
    foreach ([
        'activity_logs', 'notifications', 'transactions', 'operations', 'operation_counters',
        'variations', 'articles', 'invoices', 'clients', 'user_settings', 'users',
    ] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id')->nullable();
        $table->string('role')->nullable();
        $table->string('status')->default('active');
        $table->string('first_name');
        $table->string('last_name');
        $table->string('username')->unique();
        $table->string('email')->nullable()->unique();
        $table->string('password');
        $table->decimal('company_share', 5, 2)->default(100.00);
        $table->string('provider')->default('local');
        $table->string('provider_id')->nullable();
        $table->boolean('must_change_password')->default(false);
        $table->timestamp('email_verified_at')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('user_settings', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('currency')->default('FCFA');
        $table->integer('low_stock_threshold')->default(80);
        $table->string('language')->default('fr');
        $table->boolean('notify_stock_low')->default(true);
        $table->timestamps();
    });

    Schema::create('articles', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('name');
        $table->decimal('sale_price', 15, 2);
        $table->decimal('price_max', 12, 2)->nullable();
        $table->integer('quantity');
        $table->string('type');
        $table->timestamps();
    });

    Schema::create('variations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('article_id');
        $table->string('name');
        $table->integer('quantity');
        $table->decimal('price', 12, 2)->nullable();
        $table->decimal('cost_price', 12, 2)->nullable();
        $table->integer('low_stock_threshold')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('clients', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('name');
        $table->string('email')->nullable();
        $table->string('phone')->nullable();
        $table->string('payment_method')->default('cash');
        $table->text('billing_address')->nullable();
        $table->text('shipping_address')->nullable();
        $table->text('notes')->nullable();
        $table->timestamps();
    });

    Schema::create('invoices', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('client_id')->nullable();
        $table->string('status')->default('draft');
        $table->decimal('total', 15, 2)->default(0);
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('activity_logs', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id');
        $table->uuid('user_id');
        $table->string('action');
        $table->string('subject_type')->nullable();
        $table->uuid('subject_id')->nullable();
        $table->json('details')->nullable();
        $table->timestamp('created_at')->useCurrent();
    });

    Schema::create('operations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('created_by_user_id')->nullable();
        $table->string('type');
        $table->string('code');
        $table->string('payment_method')->nullable();
        $table->decimal('total_amount', 12, 2);
        $table->decimal('amount_received', 12, 2)->nullable();
        $table->decimal('change_given', 12, 2)->nullable();
        $table->uuid('client_id')->nullable();
        $table->uuid('invoice_id')->nullable();
        $table->text('note')->nullable();
        $table->timestamp('occurred_at');
        $table->string('idempotency_key')->nullable();
        $table->string('created_by_name')->nullable();
        $table->string('created_by_role')->nullable();
        $table->timestamps();
        $table->softDeletes();

        $table->unique(['user_id', 'code']);
        $table->unique(['user_id', 'idempotency_key']);
    });

    Schema::create('operation_counters', function (Blueprint $table) {
        $table->id();
        $table->uuid('user_id');
        $table->string('prefix', 1);
        $table->date('day');
        $table->unsignedInteger('last_value')->default(0);
        $table->timestamps();
        $table->unique(['user_id', 'prefix', 'day']);
    });

    Schema::create('transactions', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('article_id')->nullable();
        $table->uuid('variable_id')->nullable();
        $table->uuid('invoice_id')->nullable();
        $table->string('name');
        $table->integer('quantity')->nullable();
        $table->decimal('amount', 15, 2);
        $table->decimal('sale_price', 15, 2)->nullable();
        $table->string('type');
        $table->string('idempotency_key')->nullable();
        $table->string('funding_source')->nullable();
        $table->uuid('collaborator_id')->nullable();
        $table->string('payment_method')->nullable();
        $table->text('note')->nullable();
        $table->uuid('operation_id')->nullable();
        $table->timestamps();
        $table->softDeletes();

        $table->unique(['user_id', 'idempotency_key'], 'transactions_user_id_idempotency_key_unique');
    });

    Schema::create('notifications', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('type')->default('info');
        $table->string('title');
        $table->text('message');
        $table->boolean('read')->default(false);
        $table->uuid('article_id')->nullable();
        $table->string('action_url')->nullable();
        $table->timestamps();
    });

    foreach (offlineD1Migrations() as $migration) {
        $migration->up();
    }
}

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createOfflineFieldsTestSchema();
    // Mardi 1er décembre 2026, 10:00 UTC (= 10:00 à Abidjan).
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
});

function offlineOwner(): User
{
    return User::create([
        'first_name' => 'Awa',
        'last_name' => 'Koné',
        'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test',
        'password' => 'irrelevant',
    ]);
}

function offlineMember(User $owner, string $role): User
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

function offlineSimpleArticle(User $user, int $quantity, float $price = 5000): Article
{
    return Article::create([
        'user_id' => $user->id,
        'name' => 'Savon ' . Str::random(4),
        'sale_price' => $price,
        'quantity' => $quantity,
        'type' => 'simple',
    ]);
}

/** Vente envoyée par le téléphone. */
function offlineSale(array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'type' => 'sale',
        'payment_method' => 'especes',
        'offline' => true,
        'offline_code' => 'H-TEL1-0007',
        'occurred_at' => '2026-12-01T08:30:00Z',
    ], $overrides);
}

function postOffline($test, User $user, array $payload, ?string $key = null)
{
    return $test->actingAs($user)
        ->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
        ->postJson('/api/operations', $payload);
}

/*
| A. Identifiant du téléphone, idempotence
*/
test('vente du téléphone : son identifiant UUID est gardé, code officiel V-AAMMJJ attribué, code provisoire conservé', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);
    $payload = offlineSale(['lines' => [['article_id' => $article->id, 'quantity' => 2, 'unit_price' => 5000]]]);

    $response = postOffline($this, $owner, $payload)->assertStatus(201);

    expect($response->json('data.id'))->toBe($payload['id']);
    expect($response->json('data.code'))->toBe('V-261201-0001');
    expect($response->json('data.offline_code'))->toBe('H-TEL1-0007');
    expect($response->json('data.review_status'))->toBeNull();
    expect(Carbon::parse($response->json('data.occurred_at'))->equalTo(Carbon::parse('2026-12-01T08:30:00Z')))->toBeTrue();
    expect($article->fresh()->remaining_quantity)->toBe(8);
});

test('même clé d’idempotence rejouée : même opération (200), aucun doublon, stock décompté une fois', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);
    $payload = offlineSale(['lines' => [['article_id' => $article->id, 'quantity' => 3, 'unit_price' => 5000]]]);
    $key = (string) Str::uuid();

    $first = postOffline($this, $owner, $payload, $key)->assertStatus(201);
    $second = postOffline($this, $owner, $payload, $key)->assertStatus(200);

    expect($second->json('data.id'))->toBe($first->json('data.id'));
    expect($second->json('data.code'))->toBe($first->json('data.code'));
    expect(Operation::count())->toBe(1);
    expect(Transaction::count())->toBe(1);
    expect($article->fresh()->remaining_quantity)->toBe(7);
});

test('même ticket hors ligne renvoyé sous une autre clé : reconnu par son code provisoire, aucun doublon', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);
    $payload = offlineSale(['lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]]]);

    $first = postOffline($this, $owner, $payload)->assertStatus(201);
    $second = postOffline($this, $owner, array_merge($payload, ['id' => (string) Str::uuid()]))->assertStatus(200);

    expect($second->json('data.id'))->toBe($first->json('data.id'));
    expect(Operation::count())->toBe(1);
});

test('identifiant déjà utilisé par un autre compte : 409, rien n’est créé ni révélé', function () {
    $ownerA = offlineOwner();
    $ownerB = offlineOwner();
    $articleA = offlineSimpleArticle($ownerA, 10);
    $articleB = offlineSimpleArticle($ownerB, 10);

    $payload = offlineSale(['lines' => [['article_id' => $articleA->id, 'quantity' => 1, 'unit_price' => 5000]]]);
    postOffline($this, $ownerA, $payload)->assertStatus(201);

    $response = postOffline($this, $ownerB, offlineSale([
        'id' => $payload['id'],
        'offline_code' => 'H-TEL9-0001',
        'lines' => [['article_id' => $articleB->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(409)->assertJsonPath('code', 'OPERATION_ID_CONFLICT');

    expect($response->json('data'))->toBeNull();
    expect(Operation::count())->toBe(1);
    expect($articleB->fresh()->remaining_quantity)->toBe(10);
});

test('validation : identifiant non-UUID, code provisoire mal formé ou absent pour une vente hors ligne → 422', function (array $override) {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);

    postOffline($this, $owner, offlineSale(array_merge(
        ['lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]]],
        $override,
    )))->assertStatus(422);

    expect(Operation::count())->toBe(0);
})->with([
    'id non-UUID' => [['id' => '42']],
    'code provisoire mal formé' => [['offline_code' => 'V-261201-0001']],
    'code provisoire absent' => [['offline_code' => null]],
]);

/*
| B. Date réelle bornée
*/
test('vente de 3 jours : enregistrée à sa date réelle, code de ce jour-là, pas « à valider »', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);

    $response = postOffline($this, $owner, offlineSale([
        'occurred_at' => '2026-11-28T17:45:00Z',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    expect($response->json('data.code'))->toBe('V-261128-0001');
    expect($response->json('data.review_status'))->toBeNull();
});

test('vente de plus de 7 jours : acceptée, date gardée, statut « à valider » (too_old)', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);

    $response = postOffline($this, $owner, offlineSale([
        'occurred_at' => '2026-11-23T09:00:00Z',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    expect($response->json('data.review_status'))->toBe('pending');
    expect($response->json('data.review_reason'))->toBe('too_old');
    expect($response->json('data.code'))->toBe('V-261123-0001');
    expect($article->fresh()->remaining_quantity)->toBe(9);
});

test('date dans le futur au-delà de 5 min : ramenée à la réception, date du téléphone gardée, « à valider » (future_date)', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);

    $response = postOffline($this, $owner, offlineSale([
        'occurred_at' => '2026-12-01T12:00:00Z',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    expect(Carbon::parse($response->json('data.occurred_at'))->equalTo(Carbon::parse('2026-12-01T10:00:00Z')))->toBeTrue();
    expect(Carbon::parse($response->json('data.client_occurred_at'))->equalTo(Carbon::parse('2026-12-01T12:00:00Z')))->toBeTrue();
    expect($response->json('data.review_status'))->toBe('pending');
    expect($response->json('data.review_reason'))->toBe('future_date');
});

test('3 minutes d’avance (horloge un peu décalée) : tolérées, date gardée telle quelle', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);

    $response = postOffline($this, $owner, offlineSale([
        'occurred_at' => '2026-12-01T10:03:00Z',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    expect(Carbon::parse($response->json('data.occurred_at'))->equalTo(Carbon::parse('2026-12-01T10:03:00Z')))->toBeTrue();
    expect($response->json('data.review_status'))->toBeNull();
    expect($response->json('data.client_occurred_at'))->toBeNull();
});

test('dépense, apport et retrait hors ligne : identifiant du téléphone, même borne de date', function (string $type, array $line, ?string $paymentMethod) {
    $owner = offlineOwner();
    $id = (string) Str::uuid();

    $response = postOffline($this, $owner, [
        'id' => $id,
        'type' => $type,
        'payment_method' => $paymentMethod,
        'offline' => true,
        'occurred_at' => '2026-11-20T09:00:00Z',
        'lines' => [$line],
    ])->assertStatus(201);

    expect($response->json('data.id'))->toBe($id);
    expect($response->json('data.review_status'))->toBe('pending');
    expect($response->json('data.review_reason'))->toBe('too_old');
})->with([
    'dépense' => ['expense', ['name' => 'Transport', 'amount' => 2000], null],
    'apport' => ['apport', ['amount' => 50000, 'funding_source' => 'apport_personnel'], 'especes'],
    'retrait' => ['retrait', ['amount' => 10000], 'especes'],
]);

/*
| C. Code provisoire cherchable
*/
test('le code provisoire du ticket hors ligne retrouve la vente après la synchro (casse indifférente)', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10);
    $created = postOffline($this, $owner, offlineSale([
        'offline_code' => 'H-TEL1-0042',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);
    postOffline($this, $owner, offlineSale([
        'offline_code' => 'H-TEL1-0043',
        'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    $found = $this->actingAs($owner)->getJson('/api/operations?q=h-tel1-0042')->assertOk()->json('data');

    expect($found)->toHaveCount(1);
    expect($found[0]['id'])->toBe($created->json('data.id'));
});

/*
| D. Prix du téléphone, écart catalogue
*/
test('prix différent du catalogue : prix du téléphone gardé, écart signalé sur la vente et la ligne', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 10, price: 5000);

    $response = postOffline($this, $owner, offlineSale([
        'lines' => [['article_id' => $article->id, 'quantity' => 2, 'unit_price' => 4500]],
    ]))->assertStatus(201);

    expect($response->json('data.price_mismatch'))->toBeTrue();
    expect((float) $response->json('data.total_amount'))->toBe(9000.0);
    $line = $response->json('data.transactions.0');
    expect((float) $line['sale_price'])->toBe(4500.0);
    expect((float) $line['catalog_price'])->toBe(5000.0);
});

test('prix identique au catalogue (article variable : prix de la variation) : pas d’écart', function () {
    $owner = offlineOwner();
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $variation = Variation::create(['article_id' => $article->id, 'name' => 'M', 'quantity' => 5, 'price' => 12000]);
    ArticleStockService::syncVariableTotals($article);

    $response = postOffline($this, $owner, offlineSale([
        'lines' => [['article_id' => $article->id, 'variation_id' => $variation->id, 'quantity' => 1, 'unit_price' => 12000]],
    ]))->assertStatus(201);

    expect($response->json('data.price_mismatch'))->toBeFalse();
    expect((float) $response->json('data.transactions.0.catalog_price'))->toBe(12000.0);
});

/*
| E. Stock insuffisant à la synchro (option C)
*/
test('stock insuffisant hors ligne : vente acceptée, stock négatif, conflit signalé, alerte créée', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 2);

    $response = postOffline($this, $owner, offlineSale([
        'lines' => [['article_id' => $article->id, 'quantity' => 5, 'unit_price' => 5000]],
    ]))->assertStatus(201);

    expect($response->json('data.stock_conflict'))->toBeTrue();
    expect($response->json('data.transactions.0.stock_shortfall'))->toBe(3);
    expect($article->fresh()->remaining_quantity)->toBe(-3);

    $alert = Notification::where('title', 'Stock négatif')->sole();
    expect($alert->user_id)->toBe($owner->id);
    expect($alert->article_id)->toBe($article->id);
    expect($alert->audience)->toBe('managers');
    expect($alert->message)->toContain('V-261201-0001')->toContain('Stock actuel : -3');
});

test('stock déjà négatif : le manque compte toute la quantité vendue', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 1);
    postOffline($this, $owner, offlineSale(['offline_code' => 'H-TEL1-0001', 'lines' => [['article_id' => $article->id, 'quantity' => 3, 'unit_price' => 5000]]]))->assertStatus(201);

    $response = postOffline($this, $owner, offlineSale(['offline_code' => 'H-TEL1-0002', 'lines' => [['article_id' => $article->id, 'quantity' => 2, 'unit_price' => 5000]]]))->assertStatus(201);

    expect($response->json('data.transactions.0.stock_shortfall'))->toBe(2);
    expect($article->fresh()->remaining_quantity)->toBe(-4);
});

test('variation archivée pendant la période hors ligne : la vente est quand même enregistrée', function () {
    $owner = offlineOwner();
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $variation = Variation::create(['article_id' => $article->id, 'name' => 'XL', 'quantity' => 4, 'price' => 9000]);
    ArticleStockService::syncVariableTotals($article);
    $variation->delete();

    postOffline($this, $owner, offlineSale([
        'lines' => [['article_id' => $article->id, 'variation_id' => $variation->id, 'quantity' => 1, 'unit_price' => 9000]],
    ]))->assertStatus(201);

    expect(Transaction::where('variable_id', $variation->id)->count())->toBe(1);
});

test('alerte de stock négatif : visible par le propriétaire et les managers, pas par un caissier', function () {
    $owner = offlineOwner();
    $manager = offlineMember($owner, 'manager');
    $cashier = offlineMember($owner, 'cashier');
    $article = offlineSimpleArticle($owner, 1);
    // Alerte habituelle (audience NULL) : visible par tous, comme avant.
    Notification::create(['user_id' => $owner->id, 'type' => 'info', 'title' => 'Info', 'message' => 'Pour tous']);

    postOffline($this, $owner, offlineSale(['lines' => [['article_id' => $article->id, 'quantity' => 2, 'unit_price' => 5000]]]))->assertStatus(201);
    $alert = Notification::where('title', 'Stock négatif')->sole();

    // « Stock faible » (alerte habituelle, audience NULL) part aussi : visible par tous.
    $titles = fn (User $user) => collect($this->actingAs($user)->getJson('/api/notifications')->assertOk()->json('data.notifications'))->pluck('title')->sort()->values()->all();

    expect($titles($owner))->toBe(['Info', 'Stock faible', 'Stock négatif']);
    expect($titles($manager))->toBe(['Info', 'Stock faible', 'Stock négatif']);
    expect($titles($cashier))->toBe(['Info', 'Stock faible']);

    expect($this->actingAs($cashier)->getJson('/api/notifications/unread-count')->assertOk()->json('data.unread_count'))->toBe(2);
    $this->actingAs($cashier)->putJson("/api/notifications/{$alert->id}/read")->assertStatus(404);
    $this->actingAs($cashier)->putJson('/api/notifications/read-all')->assertOk();
    expect($alert->fresh()->read)->toBeFalse();
});

/*
| E bis. Article ou variation supprimés avant la synchro : la vente n'est jamais perdue
*/
test('article supprimé entre-temps : ligne gardée (nom et prix du téléphone), sans stock, vente « à valider » (article_deleted)', function () {
    $owner = offlineOwner();
    $kept = offlineSimpleArticle($owner, 10, price: 5000);
    $gone = offlineSimpleArticle($owner, 10, price: 3000);
    $goneId = $gone->id;
    $gone->delete();

    $response = postOffline($this, $owner, offlineSale([
        'amount_received' => 20000,
        'lines' => [
            ['article_id' => $kept->id, 'quantity' => 1, 'unit_price' => 5000],
            ['article_id' => $goneId, 'name' => 'Bougie parfumée', 'quantity' => 2, 'unit_price' => 3500],
        ],
    ]))->assertStatus(201);

    expect($response->json('data.review_status'))->toBe('pending');
    expect($response->json('data.review_reason'))->toBe('article_deleted');
    expect((float) $response->json('data.total_amount'))->toBe(12000.0);
    expect((float) $response->json('data.change_given'))->toBe(8000.0);

    $snapshot = Transaction::whereNull('article_id')->sole();
    expect($snapshot->name)->toBe('Bougie parfumée');
    expect($snapshot->quantity)->toBe(2);
    expect((float) $snapshot->sale_price)->toBe(3500.0);
    expect((float) $snapshot->amount)->toBe(7000.0);
    expect($snapshot->variable_id)->toBeNull();
    expect($snapshot->original_article_id)->toBe($goneId);
    expect($snapshot->catalog_price)->toBeNull();
    expect($snapshot->stock_shortfall)->toBeNull();

    // L'autre ligne suit le cas normal (stock décompté).
    expect($kept->fresh()->remaining_quantity)->toBe(9);
    expect($response->json('data.stock_conflict'))->toBeFalse();
    expect($response->json('data.price_mismatch'))->toBeFalse();
});

test('article supprimé sans nom envoyé : « Article supprimé » ; raisons cumulées avec une date ancienne', function () {
    $owner = offlineOwner();
    $gone = offlineSimpleArticle($owner, 10);
    $goneId = $gone->id;
    $gone->delete();

    $response = postOffline($this, $owner, offlineSale([
        'occurred_at' => '2026-11-20T09:00:00Z',
        'lines' => [['article_id' => $goneId, 'quantity' => 1, 'unit_price' => 2500]],
    ]))->assertStatus(201);

    expect($response->json('data.review_reason'))->toBe('too_old,article_deleted');
    expect($response->json('data.transactions.0.name'))->toBe('Article supprimé');
    expect((float) $response->json('data.total_amount'))->toBe(2500.0);
});

test('variation supprimée définitivement entre-temps : ligne gardée, stock de l’article inchangé, « à valider » (variation_deleted)', function () {
    $owner = offlineOwner();
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $kept = Variation::create(['article_id' => $article->id, 'name' => 'M', 'quantity' => 5, 'price' => 12000]);
    $gone = Variation::create(['article_id' => $article->id, 'name' => 'XXL', 'quantity' => 3, 'price' => 14000]);
    $goneId = $gone->id;
    $gone->forceDelete();
    ArticleStockService::syncVariableTotals($article);
    $before = $article->fresh()->remaining_quantity;

    $response = postOffline($this, $owner, offlineSale([
        'lines' => [['article_id' => $article->id, 'variation_id' => $goneId, 'name' => 'Robe · XXL', 'quantity' => 1, 'unit_price' => 14000]],
    ]))->assertStatus(201);

    expect($response->json('data.review_reason'))->toBe('variation_deleted');
    $line = Transaction::sole();
    expect($line->article_id)->toBeNull();
    expect($line->variable_id)->toBeNull();
    expect($line->original_article_id)->toBe($article->id);
    expect($line->original_variation_id)->toBe($goneId);
    expect($line->name)->toBe('Robe · XXL');
    expect($article->fresh()->remaining_quantity)->toBe($before);
    expect($kept->fresh()->remaining_quantity)->toBe(5);
});

test('article d’un autre compte envoyé hors ligne : jamais lié ni décompté (traité comme supprimé, « à valider »)', function () {
    $ownerA = offlineOwner();
    $ownerB = offlineOwner();
    $foreign = offlineSimpleArticle($ownerB, 10);

    postOffline($this, $ownerA, offlineSale([
        'lines' => [['article_id' => $foreign->id, 'name' => 'Inconnu', 'quantity' => 1, 'unit_price' => 1000]],
    ]))->assertStatus(201)->assertJsonPath('data.review_reason', 'article_deleted');

    expect(Transaction::sole()->article_id)->toBeNull();
    expect($foreign->fresh()->remaining_quantity)->toBe(10);
});

test('web (en ligne) : un article supprimé reste refusé (422), comme avant', function () {
    $owner = offlineOwner();
    $gone = offlineSimpleArticle($owner, 10);
    $goneId = $gone->id;
    $gone->delete();

    $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/operations', [
            'type' => 'sale',
            'payment_method' => 'wave',
            'lines' => [['article_id' => $goneId, 'quantity' => 1, 'unit_price' => 1000]],
        ])->assertStatus(422);

    expect(Operation::count())->toBe(0);
});

/*
| F. Le web ne change pas
*/
test('web (sans champs du téléphone) : stock insuffisant toujours refusé (422, même format), aucune colonne hors ligne écrite', function () {
    $owner = offlineOwner();
    $article = offlineSimpleArticle($owner, 1);

    $refused = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/operations', [
            'type' => 'sale',
            'payment_method' => 'wave',
            'lines' => [['article_id' => $article->id, 'quantity' => 2, 'unit_price' => 4000]],
        ])->assertStatus(422);
    expect($refused->json('lines'))->toBe([['index' => 0, 'name' => $article->name, 'available' => 1, 'requested' => 2]]);

    $accepted = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/operations', [
            'type' => 'sale',
            'payment_method' => 'wave',
            'occurred_at' => '2026-11-01T09:00:00Z',
            'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 4000]],
        ])->assertStatus(201);

    // Prix négocié, date ancienne : aucun marquage côté web. La réponse ne
    // contient pas les champs hors ligne (rien ne les écrit) ; en base, ce
    // sont les valeurs par défaut.
    expect($accepted->json('data'))->not->toHaveKeys(['offline_code', 'review_status', 'price_mismatch', 'stock_conflict']);
    $stored = Operation::find($accepted->json('data.id'));
    expect($stored->review_status)->toBeNull();
    expect($stored->offline_code)->toBeNull();
    expect($stored->price_mismatch)->toBeFalse();
    expect($stored->stock_conflict)->toBeFalse();
    expect(Transaction::where('operation_id', $stored->id)->sole()->catalog_price)->toBeNull();
    expect(Notification::where('title', 'Stock négatif')->count())->toBe(0);
});

/*
| Clients créés par le téléphone
*/
test('client du téléphone : identifiant gardé ; même clé rejouée → même client (200), aucun doublon', function () {
    $owner = offlineOwner();
    $id = (string) Str::uuid();
    $key = (string) Str::uuid();
    $payload = ['id' => $id, 'name' => 'Mariam Traoré', 'phone' => '0700000000'];

    $first = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => $key])->postJson('/api/clients', $payload)->assertStatus(201);
    $second = $this->actingAs($owner)->withHeaders(['Idempotency-Key' => $key])->postJson('/api/clients', $payload)->assertStatus(200);

    expect($first->json('data.id'))->toBe($id);
    expect($second->json('data.id'))->toBe($id);
    expect(Client::count())->toBe(1);
});

test('client : identifiant déjà pris par un autre compte → 409 ; clé non-UUID → 422', function () {
    $ownerA = offlineOwner();
    $ownerB = offlineOwner();
    $id = (string) Str::uuid();
    $this->actingAs($ownerA)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/clients', ['id' => $id, 'name' => 'A'])->assertStatus(201);

    $this->actingAs($ownerB)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/clients', ['id' => $id, 'name' => 'B'])
        ->assertStatus(409)->assertJsonPath('code', 'CLIENT_ID_CONFLICT');
    $this->actingAs($ownerB)->withHeaders(['Idempotency-Key' => 'abc'])->postJson('/api/clients', ['name' => 'B'])->assertStatus(422);

    expect(Client::count())->toBe(1);
    expect(Client::first()->name)->toBe('A');
});

test('client créé par le web (sans en-tête ni identifiant) : inchangé', function () {
    $owner = offlineOwner();

    $response = $this->actingAs($owner)->postJson('/api/clients', ['name' => 'Client web'])->assertStatus(201);

    expect(Str::isUuid($response->json('data.id')))->toBeTrue();
    expect(Client::first()->idempotency_key)->toBeNull();
});

/*
| Migrations réversibles
*/
test('les migrations D1 se défont et se rejouent proprement', function () {
    $migrations = offlineD1Migrations();
    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    expect(Schema::hasColumn('operations', 'offline_code'))->toBeFalse();
    expect(Schema::hasColumn('transactions', 'catalog_price'))->toBeFalse();
    expect(Schema::hasColumn('clients', 'idempotency_key'))->toBeFalse();
    expect(Schema::hasColumn('notifications', 'audience'))->toBeFalse();
    expect(Schema::hasColumn('transactions', 'original_article_id'))->toBeFalse();

    foreach ($migrations as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('operations', ['offline_code', 'review_status', 'price_mismatch', 'stock_conflict']))->toBeTrue();
});
