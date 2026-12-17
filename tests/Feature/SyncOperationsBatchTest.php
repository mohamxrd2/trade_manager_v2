<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\MemberPermission;
use App\Models\Operation;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/offline-schema.php';

/*
|--------------------------------------------------------------------------
| feat/sync-operations-batch (étape D2) — POST /api/sync/operations.
|
| Lot de ventes, dépenses, apports/retraits et créations de clients, dans
| l'ordre de création ; résultat ligne par ligne (created / duplicate /
| pending_review / rejected + raison), rejouable sans doublon, une
| transaction par ligne. Permis même pour une ancienne version de l'app
| (décision 7). Concurrence réelle sur PostgreSQL : stock juste, aucun 500.
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createOfflineFieldsTestSchema();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));
});

function syncOwner(): User
{
    return User::create([
        'first_name' => 'Awa',
        'last_name' => 'Koné',
        'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test',
        'password' => 'irrelevant',
    ]);
}

function syncCashier(User $owner): User
{
    return User::create([
        'account_id' => $owner->id,
        'role' => 'cashier',
        'first_name' => 'Koffi',
        'last_name' => 'Caisse',
        'username' => 'cashier_' . Str::random(6),
        'password' => 'irrelevant',
    ]);
}

function syncArticle(User $owner, int $quantity, float $price = 5000): Article
{
    return Article::create([
        'user_id' => $owner->id,
        'name' => 'Savon ' . Str::random(4),
        'sale_price' => $price,
        'quantity' => $quantity,
        'type' => 'simple',
    ]);
}

function syncSaleItem(Article $article, int $quantity, string $offlineCode, array $data = []): array
{
    return [
        'kind' => 'operation',
        'idempotency_key' => (string) Str::uuid(),
        'data' => array_merge([
            'id' => (string) Str::uuid(),
            'type' => 'sale',
            'payment_method' => 'especes',
            'offline_code' => $offlineCode,
            'occurred_at' => '2026-12-01T08:00:00Z',
            'lines' => [['article_id' => $article->id, 'name' => $article->name, 'quantity' => $quantity, 'unit_price' => (float) $article->sale_price]],
        ], $data),
    ];
}

function syncClientItem(array $data = []): array
{
    return [
        'kind' => 'client',
        'idempotency_key' => (string) Str::uuid(),
        'data' => array_merge(['id' => (string) Str::uuid(), 'name' => 'Mariam Traoré', 'phone' => '0700000000'], $data),
    ];
}

function postSync($test, User $user, array $items, array $headers = [])
{
    return $test->actingAs($user)->withHeaders($headers)->postJson('/api/sync/operations', ['items' => $items]);
}

/*
| Résultat ligne par ligne
*/
test('lot mixte dans l’ordre de création : client, vente pour ce client, dépense, apport, retrait — tous créés', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 10);
    $client = syncClientItem();

    $response = postSync($this, $owner, [
        $client,
        syncSaleItem($article, 2, 'H-TEL1-0001', ['client_id' => $client['data']['id']]),
        ['kind' => 'operation', 'idempotency_key' => (string) Str::uuid(), 'data' => ['id' => (string) Str::uuid(), 'type' => 'expense', 'occurred_at' => '2026-12-01T09:00:00Z', 'lines' => [['name' => 'Transport', 'amount' => 1500]]]],
        ['kind' => 'operation', 'idempotency_key' => (string) Str::uuid(), 'data' => ['id' => (string) Str::uuid(), 'type' => 'apport', 'payment_method' => 'especes', 'lines' => [['amount' => 20000, 'funding_source' => 'apport_personnel']]]],
        ['kind' => 'operation', 'idempotency_key' => (string) Str::uuid(), 'data' => ['id' => (string) Str::uuid(), 'type' => 'retrait', 'payment_method' => 'especes', 'lines' => [['amount' => 5000]]]],
    ])->assertOk();

    $results = $response->json('data.results');
    expect(collect($results)->pluck('status')->all())->toBe(['created', 'created', 'created', 'created', 'created']);
    expect(collect($results)->pluck('index')->all())->toBe([0, 1, 2, 3, 4]);
    expect($results[0]['id'])->toBe($client['data']['id']);
    expect($results[1]['code'])->toBe('V-261201-0001');
    expect($results[1]['offline_code'])->toBe('H-TEL1-0001');
    expect($response->json('data.summary'))->toBe(['created' => 5]);

    expect(Operation::find($results[1]['id'])->client_id)->toBe($client['data']['id']);
    expect(Operation::count())->toBe(4);
    expect(Client::count())->toBe(1);
    expect($article->fresh()->remaining_quantity)->toBe(8);
});

test('lot rejoué tel quel : tout « duplicate », aucun doublon, stock décompté une seule fois', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 10);
    $items = [syncClientItem(), syncSaleItem($article, 3, 'H-TEL1-0001'), syncSaleItem($article, 1, 'H-TEL1-0002')];

    $first = postSync($this, $owner, $items)->assertOk()->json('data.results');
    $second = postSync($this, $owner, $items)->assertOk()->json('data.results');

    expect(collect($second)->pluck('status')->all())->toBe(['duplicate', 'duplicate', 'duplicate']);
    expect(collect($second)->pluck('id')->all())->toBe(collect($first)->pluck('id')->all());
    expect(collect($second)->pluck('code')->all())->toBe(collect($first)->pluck('code')->all());
    expect(Operation::count())->toBe(2);
    expect(Client::count())->toBe(1);
    expect(Transaction::count())->toBe(2);
    expect($article->fresh()->remaining_quantity)->toBe(6);
});

test('une ligne refusée n’annule pas les autres (transaction par ligne), raison donnée', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 10);

    $results = postSync($this, $owner, [
        syncSaleItem($article, 1, 'H-TEL1-0001'),
        syncSaleItem($article, 1, 'H-TEL1-0002', ['payment_method' => 'bitcoin']),
        syncSaleItem($article, 1, 'H-TEL1-0003'),
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['created', 'rejected', 'created']);
    expect($results[1]['reason'])->toBe('validation');
    expect($results[1]['errors'])->toHaveKey('payment_method');
    expect(Operation::count())->toBe(2);
    expect($article->fresh()->remaining_quantity)->toBe(8);
});

test('identifiant déjà pris → rejected id_conflict ; les lignes suivantes passent', function () {
    $ownerA = syncOwner();
    $ownerB = syncOwner();
    $articleA = syncArticle($ownerA, 5);
    $articleB = syncArticle($ownerB, 5);
    $taken = syncSaleItem($articleA, 1, 'H-TELA-0001');
    postSync($this, $ownerA, [$taken])->assertOk();

    $results = postSync($this, $ownerB, [
        syncSaleItem($articleB, 1, 'H-TELB-0001', ['id' => $taken['data']['id']]),
        syncSaleItem($articleB, 1, 'H-TELB-0002'),
    ])->assertOk()->json('data.results');

    expect($results[0]['status'])->toBe('rejected');
    expect($results[0]['reason'])->toBe('id_conflict');
    expect($results[0])->not->toHaveKey('code');
    expect($results[1]['status'])->toBe('created');
});

test('vente de plus de 7 jours → pending_review ; stock insuffisant → created, stock négatif signalé', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 1);

    $results = postSync($this, $owner, [
        syncSaleItem($article, 1, 'H-TEL1-0001', ['occurred_at' => '2026-11-20T09:00:00Z']),
        syncSaleItem($article, 3, 'H-TEL1-0002'),
    ])->assertOk()->json('data.results');

    expect($results[0]['status'])->toBe('pending_review');
    expect($results[0]['review_reason'])->toBe('too_old');
    expect($results[1]['status'])->toBe('created');
    expect($results[1]['stock_conflict'])->toBeTrue();
    expect($article->fresh()->remaining_quantity)->toBe(-3);
});

test('un élément sans occurred_at est daté de sa réception ; tout envoi par la synchro est « hors ligne »', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 1);

    // Sans offline: true dans les données, le stock insuffisant reste accepté.
    $result = postSync($this, $owner, [syncSaleItem($article, 2, 'H-TEL1-0001', ['occurred_at' => null])])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('created');
    expect($result['occurred_at'])->toBe('2026-12-01T10:00:00Z');
    expect($result['stock_conflict'])->toBeTrue();
});

/*
| Permissions actuelles revérifiées à la synchro (décision 3)
*/
test('caissier : ventes et dépenses passent ; client, apport/retrait refusés (forbidden) avec ses droits actuels', function () {
    $owner = syncOwner();
    $cashier = syncCashier($owner);
    $article = syncArticle($owner, 10);

    $results = postSync($this, $cashier, [
        syncSaleItem($article, 1, 'H-TEL2-0001'),
        ['kind' => 'operation', 'idempotency_key' => (string) Str::uuid(), 'data' => ['type' => 'expense', 'lines' => [['name' => 'Sachets', 'amount' => 500]]]],
        syncClientItem(),
        ['kind' => 'operation', 'idempotency_key' => (string) Str::uuid(), 'data' => ['type' => 'retrait', 'payment_method' => 'especes', 'lines' => [['amount' => 1000]]]],
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['created', 'created', 'rejected', 'rejected']);
    expect($results[2]['reason'])->toBe('forbidden');
    expect($results[3]['reason'])->toBe('forbidden');
    expect(Operation::where('created_by_user_id', $cashier->id)->count())->toBe(2);
    expect(Operation::first()->user_id)->toBe($owner->id);
});

test('droit de vendre retiré pendant la période hors ligne : la vente est refusée à la synchro', function () {
    $owner = syncOwner();
    $cashier = syncCashier($owner);
    $article = syncArticle($owner, 10);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'sales.create', 'granted' => false]);

    $result = postSync($this, $cashier, [syncSaleItem($article, 1, 'H-TEL2-0001')])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('rejected');
    expect($result['reason'])->toBe('forbidden');
    expect(Operation::count())->toBe(0);
});

/*
| Enveloppe
*/
test('enveloppe invalide → 422 : lot vide, plus de 100 éléments, type ou clé manquants', function (array $items) {
    $owner = syncOwner();

    postSync($this, $owner, $items)->assertStatus(422);
})->with([
    'vide' => [[]],
    'trop' => [array_fill(0, 101, ['kind' => 'client', 'idempotency_key' => '00000000-0000-4000-8000-000000000000', 'data' => ['name' => 'X']])],
    'type inconnu' => [[['kind' => 'invoice', 'idempotency_key' => '00000000-0000-4000-8000-000000000000', 'data' => []]]],
    'clé absente' => [[['kind' => 'client', 'data' => ['name' => 'X']]]],
    'clé non-UUID' => [[['kind' => 'client', 'idempotency_key' => 'abc', 'data' => ['name' => 'X']]]],
]);

test('sans authentification → 401', function () {
    $this->postJson('/api/sync/operations', ['items' => []])->assertStatus(401);
});

/*
| Décision 7 : ancienne version de l'app
*/
test('app trop ancienne : 426 partout, sauf l’envoi des opérations en attente', function () {
    config(['mobile.min_app_version' => '1.4.0']);
    $owner = syncOwner();
    $article = syncArticle($owner, 10);
    $old = ['X-App-Version' => '1.2.9'];

    $this->actingAs($owner)->withHeaders($old)->getJson('/api/operations')
        ->assertStatus(426)->assertJsonPath('code', 'APP_UPDATE_REQUIRED')->assertJsonPath('min_version', '1.4.0');
    $this->actingAs($owner)->withHeaders($old + ['Idempotency-Key' => (string) Str::uuid()])->postJson('/api/operations', [])->assertStatus(426);

    postSync($this, $owner, [syncSaleItem($article, 1, 'H-TEL1-0001')], $old)
        ->assertOk()->assertJsonPath('data.results.0.status', 'created');
});

test('app trop ancienne : le 426 donne la fiche du store de la plateforme', function () {
    config([
        'mobile.min_app_version' => '1.4.0',
        'mobile.store_urls' => ['android' => 'https://play.google.com/store/apps/details?id=com.waelly.app', 'ios' => ''],
    ]);
    $owner = syncOwner();

    $this->actingAs($owner)->withHeaders(['X-App-Version' => '1.2.9', 'X-Platform' => 'android'])->getJson('/api/operations')
        ->assertStatus(426)->assertJsonPath('store_url', 'https://play.google.com/store/apps/details?id=com.waelly.app');
    // Fiche pas encore créée, plateforme inconnue ou absente : null.
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '1.2.9', 'X-Platform' => 'ios'])->getJson('/api/operations')
        ->assertStatus(426)->assertJsonPath('store_url', null);
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '1.2.9', 'X-Platform' => 'web'])->getJson('/api/operations')
        ->assertStatus(426)->assertJsonPath('store_url', null);
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '1.2.9'])->getJson('/api/operations')
        ->assertStatus(426)->assertJsonPath('store_url', null);
});

test('version à jour, version absente (web) ou contrôle désactivé : rien n’est bloqué', function () {
    $owner = syncOwner();

    config(['mobile.min_app_version' => '1.4.0']);
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '1.4.0'])->getJson('/api/operations')->assertOk();
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '2.0'])->getJson('/api/operations')->assertOk();
    $this->actingAs($owner)->getJson('/api/operations')->assertOk();

    config(['mobile.min_app_version' => '']);
    $this->actingAs($owner)->withHeaders(['X-App-Version' => '0.1.0'])->getJson('/api/operations')->assertOk();
});

/*
| Concurrence réelle (PostgreSQL) : deux téléphones et plus synchronisent en
| même temps sur le même article.
*/
test('PostgreSQL : 8 téléphones synchronisent en même temps sur le même article → stock juste, codes distincts, aucun 500, rejeu concurrent sans doublon', function () {
    $owner = syncOwner();
    $article = syncArticle($owner, 10);
    $workers = 8;
    $barrierKey = random_int(1_000_000, 9_999_999);
    // Les processus enfants vivent à l'heure RÉELLE (pas celle figée du test).
    $realHourAgo = ['occurred_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 3600)];

    // Chaque téléphone : 2 ventes d'une unité (16 unités pour 10 en stock).
    $batches = [];
    for ($w = 0; $w < $workers; $w++) {
        $batches[] = [
            syncSaleItem($article, 1, sprintf('H-TEL%d-0001', $w), $realHourAgo),
            syncSaleItem($article, 1, sprintf('H-TEL%d-0002', $w), $realHourAgo),
        ];
    }

    $pgsql = config('database.connections.pgsql');
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => (string) $pgsql['host'],
        'DB_PORT' => (string) $pgsql['port'],
        'DB_DATABASE' => (string) $pgsql['database'],
        'DB_USERNAME' => (string) $pgsql['username'],
        'DB_PASSWORD' => (string) $pgsql['password'],
        'DB_URL' => '',
        'DATABASE_URL' => '',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
    ]);

    $runRound = function (array $batches) use ($owner, $barrierKey, $workers, $env): array {
        DB::select('select pg_advisory_lock(?)', [$barrierKey]);

        $processes = [];
        foreach ($batches as $batch) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED), base_path('tests/Support/sync-operations-worker.php'), $owner->id, (string) $barrierKey, base64_encode(json_encode(['items' => $batch]))],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env
            );
            $processes[] = [$process, $pipes];
        }

        $deadline = microtime(true) + 30;
        do {
            usleep(50_000);
            $waiting = DB::selectOne(
                "select count(*) as n from pg_locks where locktype = 'advisory' and objid = ? and not granted",
                [$barrierKey]
            )->n;
        } while ($waiting < $workers && microtime(true) < $deadline);
        expect((int) $waiting)->toBe($workers);

        DB::select('select pg_advisory_unlock(?)', [$barrierKey]);

        $out = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $out[] = ['exit' => proc_close($process), 'json' => json_decode($stdout, true), 'error' => trim($stderr)];
        }

        return $out;
    };

    // 1re vague : 8 téléphones, 8 lots différents, en même temps.
    $first = $runRound($batches);
    expect(collect($first)->where('exit', '!=', 0)->pluck('error')->all())->toBe([]);
    $statuses = collect($first)->flatMap(fn ($r) => collect($r['json']['data']['results'])->pluck('status'))->countBy()->all();
    expect($statuses)->toBe(['created' => 16]);

    expect(Operation::where('user_id', $owner->id)->count())->toBe(16);
    expect(Operation::where('user_id', $owner->id)->pluck('code')->unique()->count())->toBe(16);
    // Stock juste : 10 − 16 = −6, et le manque enregistré vaut exactement 6.
    expect($article->fresh()->remaining_quantity)->toBe(-6);
    expect((int) Transaction::where('article_id', $article->id)->sum('stock_shortfall'))->toBe(6);
    expect(Operation::where('user_id', $owner->id)->where('stock_conflict', true)->count())->toBe(6);

    // 2e vague : un lot NEUF (2 ventes) envoyé par les 8 processus en même
    // temps (même téléphone qui réessaie) : 2 créations, 14 « duplicate ».
    $fresh = [syncSaleItem($article, 1, 'H-TELX-0001', $realHourAgo), syncSaleItem($article, 1, 'H-TELX-0002', $realHourAgo)];
    $second = $runRound(array_fill(0, $workers, $fresh));
    expect(collect($second)->where('exit', '!=', 0)->pluck('error')->all())->toBe([]);
    $raced = collect($second)->flatMap(fn ($r) => collect($r['json']['data']['results'])->pluck('status'))->countBy()->sortKeys()->all();
    expect($raced)->toBe(['created' => 2, 'duplicate' => 14]);
    expect(Operation::where('user_id', $owner->id)->count())->toBe(18);
    expect($article->fresh()->remaining_quantity)->toBe(-8);

    // 3e vague : le lot du téléphone 0 renvoyé par tous : rien de nouveau.
    $third = $runRound(array_fill(0, $workers, $batches[0]));
    expect(collect($third)->flatMap(fn ($r) => collect($r['json']['data']['results'])->pluck('status'))->countBy()->all())->toBe(['duplicate' => 16]);
    expect(Operation::where('user_id', $owner->id)->count())->toBe(18);
})->skip(fn () => config('database.default') !== 'pgsql', 'Concurrence réelle : PostgreSQL uniquement.');

/*
| Mêmes permissions que le web, pour chaque rôle et pour des permissions
| personnalisées : chaque type d'élément est tenté par la route web
| (POST /api/operations ou /api/clients) puis par la synchro ; les deux
| décisions (accepté / refusé) doivent être identiques.
*/
function syncPermissionCases(Article $article): array
{
    return [
        'vente' => fn () => ['type' => 'sale', 'payment_method' => 'especes', 'lines' => [['article_id' => $article->id, 'quantity' => 1, 'unit_price' => 5000]]],
        'dépense' => fn () => ['type' => 'expense', 'lines' => [['name' => 'Transport', 'amount' => 1000]]],
        'apport' => fn () => ['type' => 'apport', 'payment_method' => 'especes', 'lines' => [['amount' => 10000, 'funding_source' => 'apport_personnel']]],
        'retrait' => fn () => ['type' => 'retrait', 'payment_method' => 'especes', 'lines' => [['amount' => 2000]]],
        'client' => fn () => ['name' => 'Client ' . Str::random(4)],
    ];
}

/** @return array<string, array{web: bool, sync: bool}> */
function compareWebAndSync($test, User $user, Article $article): array
{
    $decisions = [];
    $n = 0;
    foreach (syncPermissionCases($article) as $label => $payload) {
        $isClient = $label === 'client';
        $n++;

        $web = $test->actingAs($user)
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson($isClient ? '/api/clients' : '/api/operations', $payload());
        expect($web->status())->toBeIn([201, 403]);

        $data = $payload();
        if (!$isClient && $data['type'] === 'sale') {
            $data['offline_code'] = sprintf('H-PERM-%04d', $n + random_int(0, 9000));
        }
        $sync = $test->actingAs($user)->postJson('/api/sync/operations', ['items' => [[
            'kind' => $isClient ? 'client' : 'operation',
            'idempotency_key' => (string) Str::uuid(),
            'data' => $data,
        ]]])->assertOk()->json('data.results.0');
        expect($sync['status'])->toBeIn(['created', 'rejected']);
        if ($sync['status'] === 'rejected') {
            expect($sync['reason'])->toBe('forbidden');
        }

        $decisions[$label] = ['web' => $web->status() === 201, 'sync' => $sync['status'] === 'created'];
    }

    return $decisions;
}

test('mêmes permissions que le web pour chaque rôle', function (?string $role, array $expected) {
    $owner = syncOwner();
    $user = $role === null ? $owner : User::create([
        'account_id' => $owner->id,
        'role' => $role,
        'first_name' => 'Membre',
        'last_name' => $role,
        'username' => $role . '_' . Str::random(6),
        'password' => 'irrelevant',
    ]);
    $article = syncArticle($owner, 100);

    $decisions = compareWebAndSync($this, $user, $article);

    foreach ($decisions as $label => $d) {
        expect($d['sync'])->toBe($d['web'], "« {$label} » : la synchro doit décider comme le web");
    }
    // Et ce que le web décide est bien ce que le rôle prévoit.
    expect(collect($decisions)->map(fn ($d) => $d['web'])->all())->toBe($expected);
})->with([
    'propriétaire' => [null, ['vente' => true, 'dépense' => true, 'apport' => true, 'retrait' => true, 'client' => true]],
    'manager' => ['manager', ['vente' => true, 'dépense' => true, 'apport' => true, 'retrait' => true, 'client' => true]],
    'caissier' => ['cashier', ['vente' => true, 'dépense' => true, 'apport' => false, 'retrait' => false, 'client' => false]],
    'gestionnaire de stock' => ['stock_manager', ['vente' => false, 'dépense' => false, 'apport' => false, 'retrait' => false, 'client' => false]],
    'comptable' => ['accountant', ['vente' => false, 'dépense' => false, 'apport' => false, 'retrait' => false, 'client' => false]],
]);

test('mêmes permissions que le web avec des permissions personnalisées (ajoutées et retirées)', function () {
    $owner = syncOwner();
    $cashier = syncCashier($owner);
    $article = syncArticle($owner, 100);
    // Ajoutées : créer des clients, gérer apports/retraits. Retirée : dépenses.
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'clients.manage', 'granted' => true]);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'deposits.manage', 'granted' => true]);
    MemberPermission::create(['user_id' => $cashier->id, 'permission' => 'expenses.create', 'granted' => false]);

    $decisions = compareWebAndSync($this, $cashier, $article);

    foreach ($decisions as $label => $d) {
        expect($d['sync'])->toBe($d['web'], "« {$label} » : la synchro doit décider comme le web");
    }
    expect(collect($decisions)->map(fn ($d) => $d['web'])->all())
        ->toBe(['vente' => true, 'dépense' => false, 'apport' => true, 'retrait' => true, 'client' => true]);
});
