<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D1 — destinataires d'une notification du compte. NULL (toutes les
 * notifications existantes) : visible par tous les membres, comme aujourd'hui.
 * 'managers' : propriétaire et managers seulement (alerte de stock négatif
 * après une synchro, décision 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('audience', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('audience');
        });
    }
};
