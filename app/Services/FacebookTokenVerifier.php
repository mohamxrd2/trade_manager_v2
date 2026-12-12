<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Vérifie le jeton Facebook reçu de l'app mobile (paquet flutter_facebook_auth),
 * avec la MÊME app Meta que la connexion Facebook du web (services.facebook) :
 *
 * - jeton d'accès classique (Android) : `debug_token` (jeton d'app = App ID|App
 *   Secret, côté serveur seulement) → valide, émis pour NOTRE App ID ; puis
 *   `/me` (avec appsecret_proof) pour l'identifiant, le nom et l'e-mail ;
 * - jeton « Limited Login » d'iOS (JWT OIDC) : signature avec les clés publiques
 *   de Facebook (JwksTokenDecoder), émetteur Facebook, audience = notre App ID,
 *   expiration.
 *
 * L'identifiant Facebook (`id` / `sub`) est propre à l'app Meta : le même que
 * celui que la connexion du web enregistre (provider_id).
 *
 * Erreurs : FacebookTokenException ('not_configured', 'unavailable', 'invalid').
 */
class FacebookTokenVerifier
{
    public const GRAPH_URL = 'https://graph.facebook.com/v21.0';

    public const LIMITED_JWKS_URL = 'https://limited.facebook.com/.well-known/oauth/openid/jwks/';

    public const LIMITED_ISSUERS = ['https://www.facebook.com', 'https://limited.facebook.com'];

    /** @return array{id: string, email: ?string, name: ?string, picture: ?string} */
    public function verifyAccessToken(string $accessToken): array
    {
        [$appId, $secret] = $this->app();

        $debug = $this->graph('/debug_token', [
            'input_token' => $accessToken,
            'access_token' => $appId.'|'.$secret,
        ]);
        $data = $debug['data'] ?? null;
        if (! is_array($data) || ($data['is_valid'] ?? false) !== true
            || (string) ($data['app_id'] ?? '') !== $appId || empty($data['user_id'])) {
            throw new FacebookTokenException('invalid');
        }

        $me = $this->graph('/me', [
            'fields' => 'id,name,email,picture.type(large)',
            'access_token' => $accessToken,
            'appsecret_proof' => hash_hmac('sha256', $accessToken, $secret),
        ]);
        if ((string) ($me['id'] ?? '') !== (string) $data['user_id']) {
            throw new FacebookTokenException('invalid');
        }

        return [
            'id' => (string) $me['id'],
            'email' => isset($me['email']) && is_string($me['email']) && $me['email'] !== '' ? $me['email'] : null,
            'name' => isset($me['name']) ? (string) $me['name'] : null,
            'picture' => is_string($me['picture']['data']['url'] ?? null) ? $me['picture']['data']['url'] : null,
        ];
    }

    /** @return array{id: string, email: ?string, name: ?string, picture: ?string} */
    public function verifyLimitedToken(string $jwt): array
    {
        [$appId] = $this->app();

        try {
            $claims = (new JwksTokenDecoder(self::LIMITED_JWKS_URL))->decode($jwt);
        } catch (JwksTokenException $e) {
            throw new FacebookTokenException($e->getMessage());
        }

        if (! in_array($claims['iss'] ?? null, self::LIMITED_ISSUERS, true)
            || (string) ($claims['aud'] ?? '') !== $appId
            || ! isset($claims['exp']) || empty($claims['sub'])) {
            throw new FacebookTokenException('invalid');
        }

        return [
            'id' => (string) $claims['sub'],
            'email' => isset($claims['email']) && is_string($claims['email']) && $claims['email'] !== '' ? $claims['email'] : null,
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
            'picture' => isset($claims['picture']) && is_string($claims['picture']) ? $claims['picture'] : null,
        ];
    }

    /** @return array{0: string, 1: string} App ID et App Secret (backend uniquement). */
    private function app(): array
    {
        $appId = (string) config('services.facebook.client_id');
        $secret = (string) config('services.facebook.client_secret');
        if ($appId === '' || $secret === '') {
            throw new FacebookTokenException('not_configured');
        }

        return [$appId, $secret];
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function graph(string $path, array $query): array
    {
        try {
            $response = Http::timeout(8)->acceptJson()->get(self::GRAPH_URL.$path, $query);
        } catch (\Throwable) {
            throw new FacebookTokenException('unavailable');
        }
        if ($response->serverError()) {
            throw new FacebookTokenException('unavailable');
        }
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            // 400 de Facebook : jeton expiré, révoqué ou d'une autre app.
            throw new FacebookTokenException('invalid');
        }

        return $json;
    }
}
