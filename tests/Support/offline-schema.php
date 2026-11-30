<?php

/*
|--------------------------------------------------------------------------
| Schéma de test « hors ligne » (étapes D1 et D2) : le schéma d'AVANT
| l'étape D1, puis les migrations D1 elles-mêmes — testées ainsi sur SQLite
| ET PostgreSQL. Partagé par OfflineOperationFieldsTest et
| SyncOperationsBatchTest, et par le processus enfant du test de concurrence.
|--------------------------------------------------------------------------
*/

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/sync-tombstones-schema.php';

if (!defined('OFFLINE_D1_MIGRATIONS')) {
    define('OFFLINE_D1_MIGRATIONS', [
    '2026_11_29_100000_add_offline_fields_to_operations_table.php',
    '2026_11_29_100100_add_offline_fields_to_transactions_table.php',
    '2026_11_29_100200_add_idempotency_key_to_clients_table.php',
    '2026_11_29_100300_add_audience_to_notifications_table.php',
    '2026_11_29_100400_add_original_item_ids_to_transactions_table.php',
]);
}

function offlineD1Migrations(): array
{
    return array_map(fn ($file) => require database_path("migrations/{$file}"), OFFLINE_D1_MIGRATIONS);
}

function createOfflineFieldsTestSchema(): void
{
    foreach ([
        'member_permissions', 'activity_logs', 'notifications', 'transactions', 'operations', 'operation_counters',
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

    Schema::create('member_permissions', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->uuid('user_id');
        $table->string('permission');
        $table->boolean('granted');
        $table->timestamps();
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

    createSyncTombstonesTestTable();
}

