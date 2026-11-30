<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D3 — suivi des suppressions pour la synchro de l'app mobile
 * (GET /api/sync/changes, étape D4) : une ligne par élément supprimé
 * (article, variation, client, membre), qu'il s'agisse d'une suppression
 * douce (variation archivée) ou réelle. Le téléphone retire l'élément de sa
 * base locale. Une restauration retire la ligne (l'élément revient par sa
 * date de modification).
 *
 * deleted_at en microsecondes : deux suppressions dans la même seconde
 * restent ordonnées ; l'identifiant (séquence) départage les égalités.
 * Table neuve : rien ne change pour les tables existantes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_tombstones', function (Blueprint $table) {
            $table->id();
            // Compte (propriétaire) auquel appartenait l'élément.
            $table->uuid('account_id');
            // article | variation | client | member
            $table->string('entity_type', 20);
            $table->uuid('entity_id');
            // Article d'une variation (utile au téléphone pour sa base locale).
            $table->uuid('parent_id')->nullable();
            $table->timestamp('deleted_at', 6);

            $table->foreign('account_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['entity_type', 'entity_id']);
            $table->index(['account_id', 'deleted_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_tombstones');
    }
};
