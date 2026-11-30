<?php

use App\Models\Article;
use App\Models\Company;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/sync-tombstones-schema.php';

/*
|--------------------------------------------------------------------------
| fix/api-missing-routes — routes « fantômes ».
|
| DELETE /api/articles/all et DELETE /api/transactions/all étaient déclarées
| APRÈS les routes {id} qui capturent « all » : elles n'ont jamais été
| atteignables, et le front ne les appelle pas. Ces tests figent le
| comportement réel (rien n'est supprimé en masse), avant ET après le
| retrait des routes mortes.
|
| Schéma minimal identique à TeamEquipeV2Test (SQLite ET Postgres).
|--------------------------------------------------------------------------
*/
function createDeadRoutesTestSchema(): void
{
    foreach ([
        'activity_logs', 'member_permissions', 'sessions', 'notifications', 'transactions',
        'invoices', 'stock_replenishments', 'personal_access_tokens',
        'operations', 'operation_counters', 'collaborators', 'variations', 'articles',
        'user_settings', 'companies', 'users',
    ] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id')->nullable();
        $table->string('role')->nullable();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('username')->unique();
        $table->string('email')->nullable()->unique();
        $table->string('phone')->nullable();
        $table->string('password');
        $table->decimal('company_share', 5, 2)->default(100.00);
        $table->string('profile_image')->nullable();
        $table->string('provider')->default('local');
        $table->string('provider_id')->nullable();
        $table->boolean('must_change_password')->default(false);
        $table->string('status')->default('active');
        $table->timestamp('last_login_at')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->uuid('user_id')->nullable()->index();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity')->index();
    });

    Schema::create('companies', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('name');
        $table->string('code')->nullable()->unique();
        $table->string('sector')->nullable();
        $table->text('headquarters')->nullable();
        $table->string('email')->nullable();
        $table->string('phone')->nullable();
        $table->string('legal_status')->nullable();
        $table->string('bank_account_number')->nullable();
        $table->string('tax_id')->nullable();
        $table->string('logo')->nullable();
        $table->timestamps();
    });

    Schema::create('user_settings', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id')->unique();
        $table->string('currency')->default('FCFA');
        $table->integer('low_stock_threshold')->default(80);
        $table->string('language')->default('fr');
        $table->boolean('notify_stock_low')->default(true);
        $table->boolean('notify_invoice_paid')->default(true);
        $table->boolean('notify_invoice_overdue')->default(true);
        $table->boolean('notify_team_joined')->default(true);
        $table->timestamps();
    });

    Schema::create('articles', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('name');
        $table->decimal('sale_price', 15, 2);
        $table->decimal('price_max', 15, 2)->nullable();
        $table->integer('quantity');
        $table->string('type');
        $table->string('image')->nullable();
        $table->timestamps();
    });

    Schema::create('variations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('article_id');
        $table->string('name');
        $table->integer('quantity');
        $table->decimal('price', 15, 2)->nullable();
        $table->decimal('cost_price', 15, 2)->nullable();
        $table->unsignedInteger('low_stock_threshold')->nullable();
        $table->string('image')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('collaborators', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('user_id_member')->nullable();
        $table->string('name');
        $table->string('phone', 20)->nullable();
        $table->string('email')->nullable();
        $table->decimal('part', 5, 2);
        $table->decimal('wallet', 15, 2)->default(0);
        $table->string('image')->nullable();
        $table->timestamps();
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

    Schema::create('operations', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->uuid('created_by_user_id')->nullable();
        $table->string('created_by_name')->nullable();
        $table->string('created_by_role', 32)->nullable();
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
        $table->timestamps();
        $table->softDeletes();

        $table->unique(['user_id', 'code']);
        $table->unique(['user_id', 'idempotency_key']);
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

    Schema::create('member_permissions', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('permission');
        $table->boolean('granted');
        $table->timestamps();
        $table->unique(['user_id', 'permission']);
    });

    Schema::create('activity_logs', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('account_id');
        $table->uuid('user_id')->nullable();
        $table->string('user_name')->nullable();
        $table->string('action');
        $table->string('subject_type')->nullable();
        $table->uuid('subject_id')->nullable();
        $table->json('details')->nullable();
        $table->timestamp('created_at')->useCurrent();
    });
    // Seulement ce que touche la suppression définitive d'un membre
    // (TeamService::deleteMemberPermanently()).
    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->string('tokenable_type');
        $table->uuid('tokenable_id');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
        // Migration 2026_11_28_090000 (app mobile : un jeton par appareil).
        $table->uuid('device_id')->nullable();
        $table->string('device_name', 100)->nullable();
        $table->string('platform', 20)->nullable();
        $table->string('app_version', 32)->nullable();
        $table->string('last_ip', 45)->nullable();
    });

    // Migration 2026_11_29_090000 (jetons révoqués → 401 TOKEN_REVOKED).
    Schema::dropIfExists('revoked_access_tokens');
    Schema::create('revoked_access_tokens', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('tokenable_id')->index();
        $table->string('reason', 40);
        $table->timestamp('revoked_at')->index();
    });
    foreach (['invoices', 'stock_replenishments'] as $table) {
        Schema::create($table, function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('created_by_user_id')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
        });
    }
}

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    createDeadRoutesTestSchema();
    createSyncTombstonesTestTable();
});

function deadRoutesOwner(): User
{
    $owner = User::create([
        'first_name' => 'Propriétaire',
        'last_name' => 'Routes',
        'username' => 'owner_' . Str::random(8),
        'email' => 'owner_' . Str::random(8) . '@example.test',
        'password' => Hash::make('Password123!'),
    ]);

    Company::create([
        'user_id' => $owner->id,
        'name' => 'Entreprise Routes',
        'code' => 'CODE' . Str::upper(Str::random(6)),
        'email' => 'contact@example.test',
    ]);

    return $owner;
}

test('DELETE /api/articles/all ne supprime jamais tout le stock', function () {
    $owner = deadRoutesOwner();
    Article::create(['user_id' => $owner->id, 'name' => 'Savon', 'type' => 'simple', 'quantity' => 5, 'purchase_price' => 100, 'sale_price' => 150]);
    Article::create(['user_id' => $owner->id, 'name' => 'Riz', 'type' => 'simple', 'quantity' => 5, 'purchase_price' => 100, 'sale_price' => 150]);

    $response = $this->actingAs($owner)->deleteJson('/api/articles/all');

    expect($response->status())->not->toBe(200);
    expect($response->json('count'))->toBeNull();
    expect(Article::where('user_id', $owner->id)->count())->toBe(2);
});

test('DELETE /api/transactions/all ne supprime jamais toutes les transactions', function () {
    $owner = deadRoutesOwner();
    foreach (['Vente 1', 'Vente 2'] as $name) {
        Transaction::create(['user_id' => $owner->id, 'name' => $name, 'amount' => 1000, 'type' => 'sale', 'quantity' => 1]);
    }

    $response = $this->actingAs($owner)->deleteJson('/api/transactions/all');

    expect($response->status())->not->toBe(200);
    expect($response->json('count'))->toBeNull();
    expect(Transaction::where('user_id', $owner->id)->count())->toBe(2);
});

test('la suppression unitaire d’un article et d’une transaction fonctionne toujours', function () {
    $owner = deadRoutesOwner();
    $article = Article::create(['user_id' => $owner->id, 'name' => 'Savon', 'type' => 'simple', 'quantity' => 5, 'purchase_price' => 100, 'sale_price' => 150]);
    $transaction = Transaction::create(['user_id' => $owner->id, 'name' => 'Dépense', 'amount' => 500, 'type' => 'expense']);

    $this->actingAs($owner)->deleteJson("/api/articles/{$article->id}")->assertOk();
    $this->actingAs($owner)->deleteJson("/api/transactions/{$transaction->id}")->assertOk();

    expect(Article::find($article->id))->toBeNull();
    expect(Transaction::find($transaction->id))->toBeNull();
});
