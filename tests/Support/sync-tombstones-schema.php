<?php

/*
|--------------------------------------------------------------------------
| Table sync_tombstones (étape D3) pour les schémas de test minimaux :
| depuis D3, toute suppression d'article, de variation, de client ou de
| membre y écrit une ligne. Mêmes colonnes que la migration, SANS la clé
| étrangère vers users : sous PostgreSQL, elle empêcherait les autres
| fichiers de test de supprimer puis recréer leur table users. La migration
| réelle (clé étrangère comprise) est testée dans SyncTombstonesTest.
|--------------------------------------------------------------------------
*/

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

if (!function_exists('createSyncTombstonesTestTable')) {
    function createSyncTombstonesTestTable(): void
    {
        Schema::dropIfExists('sync_tombstones');
        Schema::create('sync_tombstones', function (Blueprint $table) {
            $table->id();
            $table->uuid('account_id');
            $table->string('entity_type', 20);
            $table->uuid('entity_id');
            $table->uuid('parent_id')->nullable();
            $table->timestamp('deleted_at', 6);
            $table->unique(['entity_type', 'entity_id']);
            $table->index(['account_id', 'deleted_at', 'id']);
        });
    }
}
