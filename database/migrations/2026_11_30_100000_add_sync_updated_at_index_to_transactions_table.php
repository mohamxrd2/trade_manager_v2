<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D4 — le stock d'un article bouge à chaque vente (ligne de
 * transactions) sans toucher à l'article : GET /api/sync/changes relit les
 * lignes modifiées depuis le dernier passage (créées, supprimées ou
 * restaurées) pour renvoyer le stock à jour des articles concernés.
 * Index seul, par compte puis par date de modification (identifiant en
 * dernier pour un curseur sans trou). Aucune donnée ni colonne modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['user_id', 'updated_at', 'id'], 'transactions_sync_updated_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_sync_updated_at_index');
        });
    }
};
