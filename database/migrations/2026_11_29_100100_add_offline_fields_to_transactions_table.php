<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape D1 — sur les LIGNES d'une vente reçue hors ligne :
 * - catalog_price : prix catalogue au moment de la synchro (le prix vendu reste
 *   sale_price, celui envoyé par le téléphone — décision 5) ;
 * - stock_shortfall : quantité qui manquait en stock à la synchro (décision 1).
 * Nullables : rien ne change pour les lignes existantes ni pour le web.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('catalog_price', 15, 2)->nullable();
            $table->integer('stock_shortfall')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['catalog_price', 'stock_shortfall']);
        });
    }
};
