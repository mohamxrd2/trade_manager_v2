<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Stock restant, calculé comme les accesseurs des modèles (Article /
 * Variation::getRemainingQuantityAttribute) : quantité reçue moins les
 * quantités des lignes de vente non supprimées. En une ou deux requêtes,
 * pour GET /api/sync/stock et GET /api/sync/changes (étape D4).
 */
class StockSnapshot
{
    /**
     * Articles simples (les articles variables ont leur stock par variation).
     *
     * @param  list<string>|null  $articleIds  null : tous les articles simples du compte
     * @return list<array{article_id: string, variation_id: null, remaining_quantity: int}>
     */
    public static function forArticles(?array $articleIds, ?string $accountId = null): array
    {
        if ($articleIds === []) {
            return [];
        }

        $sold = DB::table('transactions')
            ->select('article_id', DB::raw('coalesce(sum(quantity), 0) as sold'))
            ->where('type', 'sale')
            ->whereNull('deleted_at')
            ->whereNotNull('article_id')
            ->groupBy('article_id');

        return DB::table('articles')
            ->leftJoinSub($sold, 'sold', 'sold.article_id', '=', 'articles.id')
            ->where('articles.type', 'simple')
            ->when($articleIds !== null, fn ($q) => $q->whereIn('articles.id', $articleIds))
            ->when($accountId !== null, fn ($q) => $q->where('articles.user_id', $accountId))
            ->orderBy('articles.id')
            ->get(['articles.id', 'articles.quantity', 'sold.sold'])
            ->map(fn ($r) => [
                'article_id' => $r->id,
                'variation_id' => null,
                'remaining_quantity' => (int) $r->quantity - (int) ($r->sold ?? 0),
            ])->all();
    }

    /**
     * Variations non archivées.
     *
     * @param  list<string>|null  $variationIds  null : toutes les variations du compte
     * @return list<array{article_id: string, variation_id: string, remaining_quantity: int}>
     */
    public static function forVariations(?array $variationIds, ?string $accountId = null): array
    {
        if ($variationIds === []) {
            return [];
        }

        $sold = DB::table('transactions')
            ->select('variable_id', DB::raw('coalesce(sum(quantity), 0) as sold'))
            ->where('type', 'sale')
            ->whereNull('deleted_at')
            ->whereNotNull('variable_id')
            ->groupBy('variable_id');

        return DB::table('variations')
            ->join('articles', 'articles.id', '=', 'variations.article_id')
            ->leftJoinSub($sold, 'sold', 'sold.variable_id', '=', 'variations.id')
            ->whereNull('variations.deleted_at')
            ->when($variationIds !== null, fn ($q) => $q->whereIn('variations.id', $variationIds))
            ->when($accountId !== null, fn ($q) => $q->where('articles.user_id', $accountId))
            ->orderBy('variations.id')
            ->get(['variations.id', 'variations.article_id', 'variations.quantity', 'sold.sold'])
            ->map(fn ($r) => [
                'article_id' => $r->article_id,
                'variation_id' => $r->id,
                'remaining_quantity' => (int) $r->quantity - (int) ($r->sold ?? 0),
            ])->all();
    }
}
