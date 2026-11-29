<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D1 (hors ligne) — colonnes ADDITIVES sur `operations`, toutes
 * nullables ou avec une valeur par défaut : le web ne les envoie jamais et
 * continue de fonctionner à l'identique.
 *
 * - offline_code : code provisoire du ticket hors ligne (« H-<appareil>-0007 »,
 *   décision 2), unique par compte et cherchable ;
 * - client_occurred_at : date envoyée par le téléphone quand elle a été
 *   ramenée à la date de réception (horloge du téléphone dans le futur) ;
 * - review_* : statut « à valider » (décision 4 : plus de 7 jours, ou date
 *   dans le futur) et la décision du propriétaire (valider / annuler + raison) ;
 * - price_mismatch / stock_conflict : écart de prix catalogue (décision 5) et
 *   stock devenu négatif à la synchro (décision 1, option C).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->string('offline_code', 40)->nullable();
            $table->timestamp('client_occurred_at')->nullable();
            $table->string('review_status', 20)->nullable();
            $table->string('review_reason', 40)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('reviewed_by_user_id')->nullable();
            $table->text('review_note')->nullable();
            $table->boolean('price_mismatch')->default(false);
            $table->boolean('stock_conflict')->default(false);

            $table->foreign('reviewed_by_user_id')->references('id')->on('users')->nullOnDelete();
            // NULL autorisé plusieurs fois (opérations en ligne, sans code provisoire).
            $table->unique(['user_id', 'offline_code']);
            $table->index(['user_id', 'review_status']);
        });
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->dropForeign(['reviewed_by_user_id']);
            $table->dropUnique(['user_id', 'offline_code']);
            $table->dropIndex(['user_id', 'review_status']);
            $table->dropColumn([
                'offline_code', 'client_occurred_at', 'review_status', 'review_reason',
                'reviewed_at', 'reviewed_by_user_id', 'review_note', 'price_mismatch', 'stock_conflict',
            ]);
        });
    }
};
