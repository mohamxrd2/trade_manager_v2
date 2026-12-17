<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\FacebookTokenRequest;
use App\Http\Requests\API\GoogleTokenRequest;
use App\Http\Requests\API\IssueTokenRequest;
use App\Models\ActivityLog;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\AuthUserPayload;
use App\Services\FacebookTokenException;
use App\Services\FacebookTokenVerifier;
use App\Services\GoogleIdTokenException;
use App\Services\GoogleIdTokenVerifier;
use App\Services\NotificationService;
use App\Services\SocialAccounts;
use App\Services\VerificationCodes;
use App\Support\SessionRevoker;
use App\Support\TokenRevocations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Connexion de l'app mobile par jeton Sanctum (Authorization: Bearer) — un
 * jeton par appareil. Le web (cookies/session, POST /api/login) n'est pas
 * concerné. Règles : docs/MOBILE-DECISIONS.md §6.
 *
 * - Même vérification des identifiants que le web : limite de 5 échecs par
 *   identifiant + IP sur 15 minutes (compteur PARTAGÉ avec POST /api/login),
 *   membre suspendu refusé, propriétaire à l'e-mail non vérifié → code envoyé.
 * - must_change_password : le jeton est délivré, mais toutes les routes sauf
 *   changer son code, /user, la déconnexion et le renouvellement répondent
 *   403 MUST_CHANGE_PASSWORD (comme le web).
 * - Durée de vie : config('mobile.token_lifetime_days') jours, prolongée à
 *   l'usage (AppServiceProvider, événement TokenAuthenticated).
 * - Appareils : config('mobile.max_devices') par utilisateur ; se reconnecter
 *   depuis le même appareil (device_id) remplace son jeton ; au-delà de la
 *   limite, l'appareil utilisé le moins récemment est déconnecté.
 */
class MobileTokenController extends Controller
{
    /**
     * POST /api/auth/token — identifiants → jeton pour cet appareil.
     */
    public function issue(IssueTokenRequest $request): JsonResponse
    {
        $login = $request->loginIdentifier();

        // Même clé que AuthController::login() : les échecs web et mobile
        // comptent ensemble pour un identifiant donné depuis une même IP.
        $rateLimitKey = 'login:'.strtolower($login).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            return response()->json([
                'success' => false,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Trop de tentatives de connexion. Réessayez dans quelques minutes.',
                'retry_after' => RateLimiter::availableIn($rateLimitKey),
            ], 429);
        }

        $user = filter_var($login, FILTER_VALIDATE_EMAIL)
            ? User::where('email', $login)->first()
            : User::where('username', $login)->first();

        if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
            RateLimiter::hit($rateLimitKey, 900);

            return response()->json(['success' => false, 'message' => 'Identifiants invalides'], 401);
        }

        RateLimiter::clear($rateLimitKey);

        return $this->issueFor($user, $request);
    }

    /**
     * POST /api/auth/token/google — ID token Google (google_sign_in, Android ou
     * iOS) → jeton pour cet appareil. Le token est vérifié (GoogleIdTokenVerifier) ;
     * le compte est relié ou créé comme sur le web (SocialAccounts) ; puis
     * mêmes règles que POST /api/auth/token (issueFor).
     */
    public function google(GoogleTokenRequest $request, GoogleIdTokenVerifier $verifier): JsonResponse
    {
        try {
            $identity = $verifier->verify((string) $request->input('id_token'));
        } catch (GoogleIdTokenException $e) {
            return match ($e->getMessage()) {
                'not_configured', 'unavailable' => response()->json([
                    'success' => false,
                    'code' => 'GOOGLE_UNAVAILABLE',
                    'message' => 'La connexion avec Google est momentanément indisponible.',
                ], 503),
                default => response()->json([
                    'success' => false,
                    'code' => 'GOOGLE_TOKEN_INVALID',
                    'message' => 'La connexion avec Google a échoué. Réessayez.',
                ], 401),
            };
        }

        // E-mail que Google ne garantit pas : jamais d'entrée dans un compte
        // Waelly déjà vérifié qui n'est pas relié à CE compte Google (sinon,
        // n'importe qui déclarant cette adresse chez Google y entrerait).
        // Compte nouveau ou non vérifié : créé / relié sans vérification, et
        // issueFor envoie le code (MOBILE-DECISIONS §27).
        if (! $identity['email_verified']) {
            $existing = User::where('email', $identity['email'])->first();
            if ($existing && ! $existing->isMember() && $existing->email_verified_at
                && ! ($existing->provider === 'google' && $existing->provider_id === $identity['sub'])) {
                return response()->json([
                    'success' => false,
                    'code' => 'GOOGLE_EMAIL_NOT_VERIFIED',
                    'message' => 'L\'adresse e-mail de ce compte Google n\'est pas vérifiée.',
                ], 403);
            }
        }

        try {
            // Google a vérifié l'e-mail : compte marqué vérifié, entrée directe (comme le web).
            $user = SocialAccounts::resolve('google', $identity['sub'], $identity['email'], $identity['name'], $identity['picture'], $identity['email_verified']);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== SocialAccounts::MEMBER_BLOCKED) {
                throw $e;
            }

            // Même règle et même message que le web (SocialAuthController).
            return response()->json([
                'success' => false,
                'code' => 'MEMBER_SOCIAL_LOGIN_BLOCKED',
                'message' => 'Les comptes membres d\'une équipe ne peuvent pas se connecter via Google ou Facebook. Utilisez votre identifiant et votre code.',
            ], 403);
        }

        return $this->issueFor($user, $request);
    }

    /**
     * POST /api/auth/token/facebook — jeton Facebook de l'app (flutter_facebook_auth) :
     * `access_token` (Android) vérifié auprès de Facebook, ou `authentication_token`
     * (« Limited Login » d'iOS, JWT) vérifié avec les clés publiques de Facebook — même
     * app Meta que le web. Compte relié par identifiant Facebook, sinon par e-mail
     * (SocialAccounts, comme le web), puis mêmes règles que /auth/token (issueFor).
     *
     * L'e-mail donné par Facebook est considéré comme vérifié, comme sur le web :
     * Facebook ne le transmet que confirmé par l'utilisateur (MOBILE-DECISIONS §28).
     */
    public function facebook(FacebookTokenRequest $request, FacebookTokenVerifier $verifier): JsonResponse
    {
        try {
            $identity = $request->filled('authentication_token')
                ? $verifier->verifyLimitedToken((string) $request->input('authentication_token'))
                : $verifier->verifyAccessToken((string) $request->input('access_token'));
        } catch (FacebookTokenException $e) {
            return in_array($e->getMessage(), ['not_configured', 'unavailable'], true)
                ? response()->json([
                    'success' => false,
                    'code' => 'FACEBOOK_UNAVAILABLE',
                    'message' => 'La connexion avec Facebook est momentanément indisponible.',
                ], 503)
                : response()->json([
                    'success' => false,
                    'code' => 'FACEBOOK_TOKEN_INVALID',
                    'message' => 'La connexion avec Facebook a échoué. Réessayez.',
                ], 401);
        }

        // Sans e-mail partagé : seulement un compte déjà relié à ce Facebook (le web
        // refuse aussi : « email_not_shared »).
        if ($identity['email'] === null && ! SocialAccounts::linkedTo('facebook', $identity['id'])) {
            return response()->json([
                'success' => false,
                'code' => 'FACEBOOK_EMAIL_REQUIRED',
                'message' => 'Ton compte Facebook doit partager une adresse e-mail pour te connecter.',
            ], 422);
        }

        try {
            $user = $identity['email'] === null
                ? SocialAccounts::linkedTo('facebook', $identity['id'])
                : SocialAccounts::resolve('facebook', $identity['id'], $identity['email'], $identity['name'], $identity['picture'], true);
            if ($user->isMember()) {
                throw new \RuntimeException(SocialAccounts::MEMBER_BLOCKED);
            }
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== SocialAccounts::MEMBER_BLOCKED) {
                throw $e;
            }

            return response()->json([
                'success' => false,
                'code' => 'MEMBER_SOCIAL_LOGIN_BLOCKED',
                'message' => 'Les comptes membres d\'une équipe ne peuvent pas se connecter via Google ou Facebook. Utilisez votre identifiant et votre code.',
            ], 403);
        }

        return $this->issueFor($user, $request);
    }

    /**
     * Identité vérifiée (mot de passe, Google ou Facebook) → jeton pour cet appareil :
     * membre suspendu refusé, propriétaire à l'e-mail non vérifié → code
     * envoyé, appareils limités, notification « nouvel appareil ».
     */
    private function issueFor(User $user, Request $request): JsonResponse
    {
        if ($user->isMember() && $user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'code' => 'ACCOUNT_SUSPENDED',
                'message' => 'Votre accès a été suspendu. Contactez le responsable.',
            ], 403);
        }

        if ($user->isOwner() && ! $user->email_verified_at) {
            // Même parcours que le web : l'app saisit le code reçu par e-mail
            // (POST /api/register/verify), puis redemande un jeton.
            return response()->json([
                'success' => false,
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Votre email n\'est pas vérifié. Un code de vérification vient de vous être envoyé.',
                'data' => VerificationCodes::startLoginVerification($user),
            ], 403);
        }

        [$newToken, $revoked, $newDevice] = DB::transaction(function () use ($user, $request) {
            // Verrou sur l'utilisateur : deux connexions simultanées ne
            // peuvent pas dépasser ensemble la limite d'appareils.
            User::whereKey($user->id)->lockForUpdate()->first();

            // Même appareil : son ancien jeton est remplacé (pas compté deux fois).
            $known = $this->tokensOf($user)->where('device_id', $request->input('device_id'))->exists();
            $this->tokensOf($user)->where('device_id', $request->input('device_id'))->delete();

            $revoked = $this->revokeLeastRecentlyUsedBeyondLimit($user, (int) config('mobile.max_devices') - 1);

            $newToken = $this->createDeviceToken($user, [
                'device_id' => $request->input('device_id'),
                'device_name' => $request->input('device_name'),
                'platform' => $request->input('platform'),
                'app_version' => $request->input('app_version'),
                'last_ip' => $request->ip(),
            ]);

            return [$newToken, $revoked, ! $known];
        });

        // Appareil jamais vu pour cet utilisateur (une reconnexion du même téléphone ne compte pas).
        if ($newDevice) {
            NotificationService::notifyNewDevice($user, (string) $request->input('device_name'));
        }

        $user->forceFill(['last_login_at' => now()])->save();

        if ($user->isMember()) {
            // Même entrée de journal que la connexion web d'un membre.
            ActivityLog::create([
                'account_id' => $user->accountId(),
                'user_id' => $user->id,
                'action' => 'team.member_login',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $newToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $this->iso($newToken->accessToken->expires_at),
                'device' => $this->devicePayload($newToken->accessToken, $newToken->accessToken->id),
                'revoked_devices' => $revoked,
                'user' => AuthUserPayload::for($user),
            ],
        ], 201);
    }

    /**
     * POST /api/auth/token/refresh — nouveau jeton pour CET appareil (rotation) ;
     * l'ancien est supprimé. Permet aussi de mettre à jour la version de l'app.
     */
    public function refresh(Request $request): JsonResponse
    {
        $current = SessionRevoker::currentTokenOf($request->user());
        if (! $current) {
            return $this->notATokenSession();
        }

        $validated = $request->validate([
            'app_version' => ['nullable', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+([+-][0-9A-Za-z.-]+)?$/'],
        ]);

        $user = $request->user();

        $newToken = DB::transaction(function () use ($user, $current, $validated, $request) {
            $newToken = $this->createDeviceToken($user, [
                'device_id' => $current->device_id,
                'device_name' => $current->device_name ?? $current->name,
                'platform' => $current->platform,
                'app_version' => $validated['app_version'] ?? $current->app_version,
                'last_ip' => $request->ip(),
            ], $current->name);

            $current->delete();

            return $newToken;
        });

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $newToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $this->iso($newToken->accessToken->expires_at),
                'device' => $this->devicePayload($newToken->accessToken, $newToken->accessToken->id),
            ],
        ]);
    }

    /**
     * POST /api/auth/token/logout — déconnecte CET appareil (son jeton est
     * supprimé) ; les autres appareils restent connectés.
     */
    public function logout(Request $request): JsonResponse
    {
        $current = SessionRevoker::currentTokenOf($request->user());
        if (! $current) {
            return $this->notATokenSession();
        }

        $current->delete();

        return response()->json(['success' => true, 'message' => 'Déconnexion réussie']);
    }

    /**
     * GET /api/auth/devices — mes appareils connectés (jetons). Disponible
     * aussi depuis le web (session) : le propriétaire voit ses téléphones.
     */
    public function devices(Request $request): JsonResponse
    {
        $currentId = SessionRevoker::currentTokenOf($request->user())?->id;

        $devices = $this->tokensOf($request->user())
            ->orderByDesc(DB::raw('COALESCE(last_used_at, created_at)'))
            ->get()
            ->map(fn (PersonalAccessToken $token) => $this->devicePayload($token, $currentId))
            ->values();

        return response()->json(['success' => true, 'data' => $devices]);
    }

    /**
     * DELETE /api/auth/devices/{id} — déconnecte l'un de MES appareils.
     */
    public function revokeDevice(Request $request, string $id): JsonResponse
    {
        $token = $this->tokensOf($request->user())->whereKey($id)->first();

        if (! $token) {
            return response()->json(['success' => false, 'message' => 'Appareil introuvable'], 404);
        }

        // Sauf l'appareil courant (il se déconnecte lui-même) : « appareil déconnecté ».
        if ($token->id !== SessionRevoker::currentTokenOf($request->user())?->id) {
            TokenRevocations::record([$token], $request->user()->id, TokenRevocations::DEVICE_REVOKED);
        }
        $token->delete();

        return response()->json(['success' => true, 'message' => 'Appareil déconnecté']);
    }

    private function tokensOf(User $user)
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->id);
    }

    /**
     * Supprime les jetons utilisés le moins récemment jusqu'à n'en garder
     * que $keep. Renvoie les appareils déconnectés (pour l'afficher à l'utilisateur).
     *
     * @return array<int, array<string, mixed>>
     */
    private function revokeLeastRecentlyUsedBeyondLimit(User $user, int $keep): array
    {
        $tokens = $this->tokensOf($user)
            ->orderByDesc(DB::raw('COALESCE(last_used_at, created_at)'))
            ->get();

        $revoked = [];
        $beyond = $tokens->slice(max($keep, 0));
        TokenRevocations::record($beyond, $user->id, TokenRevocations::DEVICE_LIMIT);
        foreach ($beyond as $token) {
            $revoked[] = $this->devicePayload($token, null);
            $token->delete();
        }

        return $revoked;
    }

    /**
     * @param  array<string, mixed>  $device
     */
    private function createDeviceToken(User $user, array $device, ?string $name = null)
    {
        $expiresAt = now()->addDays((int) config('mobile.token_lifetime_days'));

        $newToken = $user->createToken($name ?? (string) $device['device_name'], ['*'], $expiresAt);
        $newToken->accessToken->forceFill($device)->save();

        return $newToken;
    }

    /**
     * @return array<string, mixed>
     */
    private function devicePayload(PersonalAccessToken $token, ?string $currentTokenId): array
    {
        return [
            'id' => $token->id,
            'device_id' => $token->device_id,
            'device_name' => $token->device_name ?? $token->name,
            'platform' => $token->platform,
            'app_version' => $token->app_version,
            'last_used_at' => $this->iso($token->last_used_at),
            'created_at' => $this->iso($token->created_at),
            'expires_at' => $this->iso($token->expires_at),
            'is_current' => $currentTokenId !== null && $token->id === $currentTokenId,
        ];
    }

    /** Dates échangées en UTC, ISO 8601 avec fuseau (décision §12). */
    private function iso(?Carbon $date): ?string
    {
        return $date?->copy()->utc()->toIso8601String();
    }

    private function notATokenSession(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'NOT_A_TOKEN_SESSION',
            'message' => 'Cette action concerne la connexion par jeton (app mobile).',
        ], 400);
    }
}
