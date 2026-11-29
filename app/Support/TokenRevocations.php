<?php

namespace App\Support;

use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jetons de l'app mobile supprimés AUTREMENT que par l'appareil lui-même
 * (déconnexion, renouvellement) : on garde leur identifiant pour que
 * l'appareil reçoive 401 TOKEN_REVOKED (« appareil déconnecté ») au lieu de
 * TOKEN_EXPIRED (« session expirée »). Le web (cookies) n'est pas concerné.
 */
class TokenRevocations
{
    public const DEVICE_LIMIT = 'device_limit';       // 6e appareil : le moins récemment utilisé
    public const DEVICE_REVOKED = 'device_revoked';   // « Mes appareils » (app ou web)
    public const SESSIONS_REVOKED = 'sessions_revoked'; // rôle, accès, code changés par le responsable, mot de passe changé
    public const MEMBER_SUSPENDED = 'member_suspended';

    /**
     * Note les jetons (modèles ou identifiants) comme révoqués AVANT leur suppression.
     *
     * @param  iterable<PersonalAccessToken|string>  $tokens
     */
    public static function record(iterable $tokens, string $userId, string $reason): void
    {
        $now = now();
        $rows = [];
        foreach ($tokens as $token) {
            $id = $token instanceof PersonalAccessToken ? $token->id : (string) $token;
            $rows[] = ['id' => $id, 'tokenable_id' => $userId, 'reason' => $reason, 'revoked_at' => $now];
        }
        if ($rows === []) {
            return;
        }

        DB::table('revoked_access_tokens')->upsert($rows, ['id'], ['reason', 'revoked_at']);
    }

    /**
     * Supprime les révocations de plus de `$days` jours (tâche planifiée de
     * minuit, `tokens:prune-revoked`) : un jeton ne vit pas plus de 90 jours.
     */
    public static function prune(int $days = 90): int
    {
        return DB::table('revoked_access_tokens')->where('revoked_at', '<', now()->subDays($days))->delete();
    }

    /**
     * Code d'un 401 pour une requête en jeton Bearer : TOKEN_REVOKED si ce jeton a
     * été révoqué, sinon TOKEN_EXPIRED (expiré, purgé ou inconnu). null sans jeton
     * Bearer (web en cookies : réponse inchangée).
     */
    public static function codeFor(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (! $bearer) {
            return null;
        }

        // Format Sanctum : « <id>|<secret> ».
        $id = str_contains($bearer, '|') ? explode('|', $bearer, 2)[0] : null;

        // Identifiant non-UUID : jeton mal formé, jamais révoqué (et la colonne
        // uuid de PostgreSQL refuserait la requête).
        if ($id !== null && Str::isUuid($id) && DB::table('revoked_access_tokens')->where('id', $id)->exists()) {
            return 'TOKEN_REVOKED';
        }

        return 'TOKEN_EXPIRED';
    }
}
