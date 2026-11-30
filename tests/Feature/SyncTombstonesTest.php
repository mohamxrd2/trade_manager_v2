<?php

use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Models\Variation;
use App\Services\ArticleStockService;
use App\Support\SyncTombstones;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/offline-schema.php';

/*
|--------------------------------------------------------------------------
| feat/sync-tombstones-indexes (étape D3) — suivi des suppressions pour la
| synchro de l'app mobile (articles, variations, clients, membres) et index
| sur updated_at. Les moyens de paiement sont une liste fixe dans le code
| (OperationIntake::PAYMENT_METHODS) : rien à supprimer, rien à suivre.
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createOfflineFieldsTestSchema();
});

function tombOwner(): User
{
    return User::create([
        'first_name' => 'Awa',
        'last_name' => 'Koné',
        'username' => 'owner_' . Str::random(6),
        'email' => Str::random(8) . '@example.test',
        'password' => 'irrelevant',
    ]);
}

function tombVariableArticle(User $owner, array $names): array
{
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Robe', 'sale_price' => 0, 'quantity' => 0, 'type' => 'variable']);
    $variations = array_map(fn ($name) => Variation::create(['article_id' => $article->id, 'name' => $name, 'quantity' => 3, 'price' => 9000]), $names);
    ArticleStockService::syncVariableTotals($article);

    return [$article, $variations];
}

function tombstones(): array
{
    return DB::table('sync_tombstones')->orderBy('id')->get()
        ->map(fn ($r) => [$r->entity_type, $r->entity_id, $r->account_id, $r->parent_id])
        ->all();
}

test('article simple supprimé : une suppression notée pour son compte', function () {
    $owner = tombOwner();
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Savon', 'sale_price' => 500, 'quantity' => 5, 'type' => 'simple']);

    $article->delete();

    expect(tombstones())->toBe([['article', $article->id, $owner->id, null]]);
});

test('article variable supprimé : l’article ET toutes ses variations (archivées comprises), parent noté', function () {
    $owner = tombOwner();
    [$article, [$m, $l]] = tombVariableArticle($owner, ['M', 'L']);
    $l->delete(); // archivée avant
    DB::table('sync_tombstones')->delete();

    $article->delete();

    expect(collect(tombstones())->sortBy(fn ($t) => $t[0] . $t[1])->values()->all())->toBe(
        collect([
            ['article', $article->id, $owner->id, null],
            ['variation', $m->id, $owner->id, $article->id],
            ['variation', $l->id, $owner->id, $article->id],
        ])->sortBy(fn ($t) => $t[0] . $t[1])->values()->all()
    );
});

test('variation archivée (suppression douce) puis supprimée définitivement : une seule ligne, date mise à jour', function () {
    $owner = tombOwner();
    [$article, [$m]] = tombVariableArticle($owner, ['M']);

    $this->travelTo(Carbon::parse('2026-12-01T10:00:00.250Z'));
    $m->delete();
    $first = DB::table('sync_tombstones')->value('deleted_at');

    $this->travelTo(Carbon::parse('2026-12-01T10:05:00.500Z'));
    $m->forceDelete();

    expect(tombstones())->toBe([['variation', $m->id, $owner->id, $article->id]]);
    expect(Carbon::parse(DB::table('sync_tombstones')->value('deleted_at'))->greaterThan(Carbon::parse($first)))->toBeTrue();
});

test('variation restaurée : sa suppression n’est plus transmise', function () {
    $owner = tombOwner();
    [, [$m]] = tombVariableArticle($owner, ['M']);

    $m->delete();
    expect(tombstones())->toHaveCount(1);

    $m->restore();
    expect(tombstones())->toBe([]);
});

test('client supprimé : noté pour son compte', function () {
    $owner = tombOwner();
    $client = Client::create(['user_id' => $owner->id, 'name' => 'Mariam']);

    $client->delete();

    expect(tombstones())->toBe([['client', $client->id, $owner->id, null]]);
});

test('membre supprimé définitivement : noté pour le compte ; le propriétaire, lui, n’écrit rien', function () {
    $owner = tombOwner();
    $member = User::create([
        'account_id' => $owner->id,
        'role' => 'cashier',
        'first_name' => 'Koffi',
        'last_name' => 'Caisse',
        'username' => 'cashier_' . Str::random(6),
        'password' => 'irrelevant',
    ]);
    $otherOwner = tombOwner();

    $member->delete();
    $otherOwner->delete();

    expect(tombstones())->toBe([['member', $member->id, $owner->id, null]]);
});

test('chaque compte ne voit que ses suppressions (account_id juste)', function () {
    $a = tombOwner();
    $b = tombOwner();
    Client::create(['user_id' => $a->id, 'name' => 'A'])->delete();
    Client::create(['user_id' => $b->id, 'name' => 'B'])->delete();

    expect(DB::table('sync_tombstones')->where('account_id', $a->id)->count())->toBe(1);
    expect(DB::table('sync_tombstones')->where('account_id', $b->id)->count())->toBe(1);
});

test('deux suppressions dans la même seconde restent ordonnées (microsecondes, puis identifiant)', function () {
    $owner = tombOwner();
    $c1 = Client::create(['user_id' => $owner->id, 'name' => '1']);
    $c2 = Client::create(['user_id' => $owner->id, 'name' => '2']);

    $this->travelTo(Carbon::parse('2026-12-01T10:00:00.100000Z'));
    $c1->delete();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00.900000Z'));
    $c2->delete();

    $rows = DB::table('sync_tombstones')->orderBy('deleted_at')->orderBy('id')->get();
    expect($rows->pluck('entity_id')->all())->toBe([$c1->id, $c2->id]);
    expect(Carbon::parse($rows[0]->deleted_at)->format('u'))->toBe('100000');
    expect(Carbon::parse($rows[1]->deleted_at)->format('u'))->toBe('900000');
});

test('purge planifiée : seules les suppressions de plus de 90 jours sont effacées', function () {
    $owner = tombOwner();
    $old = Client::create(['user_id' => $owner->id, 'name' => 'Ancien']);
    $recent = Client::create(['user_id' => $owner->id, 'name' => 'Récent']);

    $this->travelTo(Carbon::parse('2026-08-01T10:00:00Z'));
    $old->delete();
    $this->travelTo(Carbon::parse('2026-11-01T10:00:00Z'));
    $recent->delete();
    $this->travelTo(Carbon::parse('2026-12-01T10:00:00Z'));

    Artisan::call('sync:prune-tombstones');

    expect(DB::table('sync_tombstones')->pluck('entity_id')->all())->toBe([$recent->id]);
});

/*
| Migrations D3 réelles (clé étrangère comprise), puis défaites.
*/
test('migrations D3 : table des suppressions (clé étrangère vers users) et index updated_at, réversibles', function () {
    Schema::dropIfExists('sync_tombstones');
    $tombstones = require database_path('migrations/2026_11_30_090000_create_sync_tombstones_table.php');
    $indexes = require database_path('migrations/2026_11_30_090100_add_sync_updated_at_indexes.php');

    $tombstones->up();
    $indexes->up();

    expect(Schema::hasColumns('sync_tombstones', ['id', 'account_id', 'entity_type', 'entity_id', 'parent_id', 'deleted_at']))->toBeTrue();
    foreach (['articles' => 'articles_sync_updated_at_index', 'variations' => 'variations_sync_updated_at_index', 'clients' => 'clients_sync_updated_at_index', 'users' => 'users_sync_updated_at_index'] as $table => $index) {
        expect(Schema::hasIndex($table, $index))->toBeTrue("{$table} : {$index}");
    }

    // Clé étrangère : la suppression d'un compte efface ses lignes.
    $owner = tombOwner();
    Client::create(['user_id' => $owner->id, 'name' => 'X'])->delete();
    expect(DB::table('sync_tombstones')->count())->toBe(1);
    DB::table('users')->where('id', $owner->id)->delete();
    expect(DB::table('sync_tombstones')->count())->toBe(0);

    $indexes->down();
    $tombstones->down();

    expect(Schema::hasTable('sync_tombstones'))->toBeFalse();
    expect(Schema::hasIndex('articles', 'articles_sync_updated_at_index'))->toBeFalse();
});
