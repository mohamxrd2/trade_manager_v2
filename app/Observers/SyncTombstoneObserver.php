<?php

namespace App\Observers;

use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Models\Variation;
use App\Support\SyncTombstones;
use Illuminate\Database\Eloquent\Model;

/**
 * Note chaque suppression d'article, de variation (archivage compris), de
 * client et de membre pour la synchro de l'app mobile (étape D3).
 *
 * Supprimer un article supprime ses variations par cascade en base, sans
 * évènement Eloquent : leurs identifiants sont relevés juste avant (deleting)
 * et notés avec celui de l'article.
 */
class SyncTombstoneObserver
{
    /** @var array<string, list<string>> variations d'un article en cours de suppression */
    private static array $variationsOfDeletedArticle = [];

    public function deleting(Model $model): void
    {
        if ($model instanceof Article) {
            self::$variationsOfDeletedArticle[$model->id] = Variation::withTrashed()
                ->where('article_id', $model->id)
                ->pluck('id')
                ->all();
        }
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof Article) {
            SyncTombstones::record($model->user_id, SyncTombstones::ARTICLE, $model->id);
            foreach (self::$variationsOfDeletedArticle[$model->id] ?? [] as $variationId) {
                SyncTombstones::record($model->user_id, SyncTombstones::VARIATION, $variationId, $model->id);
            }
            unset(self::$variationsOfDeletedArticle[$model->id]);

            return;
        }

        if ($model instanceof Variation) {
            $accountId = Article::whereKey($model->article_id)->value('user_id');
            if ($accountId !== null) {
                SyncTombstones::record($accountId, SyncTombstones::VARIATION, $model->id, $model->article_id);
            }

            return;
        }

        if ($model instanceof Client) {
            SyncTombstones::record($model->user_id, SyncTombstones::CLIENT, $model->id);

            return;
        }

        // Seulement un membre d'équipe (le compte propriétaire, lui, emporte tout).
        if ($model instanceof User && $model->account_id !== null) {
            SyncTombstones::record($model->account_id, SyncTombstones::MEMBER, $model->id);
        }
    }

    public function restored(Model $model): void
    {
        if ($model instanceof Variation) {
            SyncTombstones::forget(SyncTombstones::VARIATION, $model->id);
        }
    }
}
