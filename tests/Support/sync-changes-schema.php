<?php

/*
|--------------------------------------------------------------------------
| Schéma de test de la synchro (étape D4) : schéma « hors ligne » (D1) plus
| les tables lues par GET /api/sync/changes (entreprise, ticket, équipe) et
| les colonnes des fiches articles/variations. Partagé par SyncChangesTest
| et CostPriceVisibilityTest.
|--------------------------------------------------------------------------
*/

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/offline-schema.php';

if (!function_exists('createSyncChangesTestSchema')) {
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
}
