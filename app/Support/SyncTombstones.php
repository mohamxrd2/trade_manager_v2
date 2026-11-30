<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Suppressions à transmettre à l'app mobile (table sync_tombstones, étape D3) :
 * le téléphone retire l'élément de sa base locale à la prochaine synchro
 * (GET /api/sync/changes, étape D4). Alimenté par SyncTombstoneObserver.
 */
class SyncTombstones
{
    public const ARTICLE = 'article';
    public const VARIATION = 'variation';
    public const CLIENT = 'client';
    public const MEMBER = 'member';

    /**
     * Note la suppression (rejouable : une seule ligne par élément, la date est
     * mise à jour — ex. variation archivée puis supprimée définitivement).
     */
    public static function record(string $accountId, string $type, string $id, ?string $parentId = null): void
    {
        DB::table('sync_tombstones')->upsert(
            [[
                'account_id' => $accountId,
                'entity_type' => $type,
                'entity_id' => $id,
                'parent_id' => $parentId,
                'deleted_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
            ]],
            ['entity_type', 'entity_id'],
            ['account_id', 'parent_id', 'deleted_at']
        );
    }

    /** Élément restauré : il revient par sa date de modification, plus de suppression à transmettre. */
    public static function forget(string $type, string $id): void
    {
        DB::table('sync_tombstones')->where('entity_type', $type)->where('entity_id', $id)->delete();
    }

    /**
     * Supprime les lignes de plus de `$days` jours (tâche planifiée
     * `sync:prune-tombstones`). Un téléphone dont la dernière synchro est plus
     * ancienne refait une synchro complète (étape D4).
     */
    public static function prune(int $days): int
    {
        return DB::table('sync_tombstones')->where('deleted_at', '<', Carbon::now('UTC')->subDays($days))->delete();
    }
}
