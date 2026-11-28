<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App mobile — jetons révoqués (appareil déconnecté, 6e appareil, sessions
 * révoquées, membre suspendu) : leur identifiant est gardé le temps de leur
 * durée de vie pour répondre 401 TOKEN_REVOKED (et non TOKEN_EXPIRED) à
 * l'appareil concerné. Uniquement une TABLE AJOUTÉE : rien d'existant ne change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revoked_access_tokens', function (Blueprint $table) {
            // Identifiant du jeton supprimé (personal_access_tokens.id).
            $table->uuid('id')->primary();
            $table->uuid('tokenable_id')->index();
            $table->string('reason', 40);
            $table->timestamp('revoked_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revoked_access_tokens');
    }
};
