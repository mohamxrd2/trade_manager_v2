<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App mobile — un jeton Sanctum par appareil : identifiant de l'appareil,
 * nom affiché, plateforme, version de l'app et dernière adresse IP
 * (last_used_at et expires_at existent déjà).
 *
 * Uniquement des AJOUTS de colonnes nullables et d'un index : aucune donnée
 * existante modifiée, le web (sessions) n'utilise pas cette table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->uuid('device_id')->nullable();
            $table->string('device_name', 100)->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('last_ip', 45)->nullable();

            $table->index(['tokenable_id', 'device_id'], 'personal_access_tokens_tokenable_device_index');
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex('personal_access_tokens_tokenable_device_index');
            $table->dropColumn(['device_id', 'device_name', 'platform', 'app_version', 'last_ip']);
        });
    }
};
