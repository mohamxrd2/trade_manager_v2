<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D1 (correction) — vente hors ligne d'un article ou d'une variation
 * supprimés entre-temps : la ligne est gardée (on ne perd jamais une vente
 * encaissée) avec un instantané du nom et du prix envoyés par le téléphone,
 * SANS mouvement de stock — article_id et variable_id restent donc NULL (le
 * stock d'un article additionne les lignes qui portent son article_id).
 * L'identifiant d'origine est gardé ici, sans clé étrangère (il n'existe plus).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->uuid('original_article_id')->nullable();
            $table->uuid('original_variation_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['original_article_id', 'original_variation_id']);
        });
    }
};
