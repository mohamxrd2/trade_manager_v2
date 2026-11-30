<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D3 — index pour « tout ce qui a changé depuis » (GET /api/sync/changes,
 * étape D4) : par compte puis par date de modification, l'identifiant en
 * dernier pour un curseur sans trou quand deux modifications ont la même
 * seconde. Index seuls : aucune donnée ni colonne modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->index(['user_id', 'updated_at', 'id'], 'articles_sync_updated_at_index');
        });
        Schema::table('variations', function (Blueprint $table) {
            $table->index(['article_id', 'updated_at', 'id'], 'variations_sync_updated_at_index');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->index(['user_id', 'updated_at', 'id'], 'clients_sync_updated_at_index');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->index(['account_id', 'updated_at', 'id'], 'users_sync_updated_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('articles', fn (Blueprint $table) => $table->dropIndex('articles_sync_updated_at_index'));
        Schema::table('variations', fn (Blueprint $table) => $table->dropIndex('variations_sync_updated_at_index'));
        Schema::table('clients', fn (Blueprint $table) => $table->dropIndex('clients_sync_updated_at_index'));
        Schema::table('users', fn (Blueprint $table) => $table->dropIndex('users_sync_updated_at_index'));
    }
};
