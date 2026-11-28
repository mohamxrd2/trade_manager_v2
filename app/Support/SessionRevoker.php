<?php

namespace App\Support;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Révocation des accès d'un utilisateur (suspension, changement de rôle ou
 * de permissions, réinitialisation du code, suppression).
 *
 * Deux façons d'être connecté coexistent :
 * - le web : session Sanctum/SPA (guard "web", SESSION_DRIVER=database) →
 *   supprimer les lignes de la table `sessions` ;
 * - l'app mobile : jetons Sanctum (Authorization: Bearer) → supprimer les
 *   lignes de `personal_access_tokens`.
 *
 * revoke() ferme les deux : la prochaine requête de cet utilisateur, quel
 * que soit son navigateur ou son téléphone, échouera l'authentification.
 */
class SessionRevoker
{
    public static function revoke(string $userId): void
    {
        DB::table('sessions')->where('user_id', $userId)->delete();
        self::revokeTokens($userId);
    }

    /**
     * Supprime les jetons d'accès de l'utilisateur, sauf éventuellement
     * celui de la requête en cours (ex. changement de mot de passe depuis
     * l'app : l'appareil qui le change reste connecté, les autres non).
     */
    public static function revokeTokens(string $userId, ?string $exceptTokenId = null): void
    {
        $query = PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->when($exceptTokenId, fn ($query) => $query->where('id', '!=', $exceptTokenId));

        // Les appareils concernés recevront 401 TOKEN_REVOKED (pas « session expirée »).
        TokenRevocations::record((clone $query)->pluck('id'), $userId, TokenRevocations::SESSIONS_REVOKED);
        $query->delete();
    }

    /**
     * Jeton Sanctum de la requête en cours, ou null pour une session web
     * (Sanctum utilise alors un TransientToken, qui n'est pas en base).
     */
    public static function currentTokenOf(?User $user): ?PersonalAccessToken
    {
        $token = $user?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }
}
