<?php

namespace App\Services;

/**
 * Vérifie un ID token Google reçu de l'app mobile (Android ou iOS, paquet
 * google_sign_in) — https://developers.google.com/identity/sign-in/ios/backend-auth :
 *
 * - signature RS256 avec les clés publiques de Google (JwksTokenDecoder : JWKS
 *   en cache, relu une fois si la clé est inconnue) ;
 * - émetteur accounts.google.com ;
 * - audience = l'un de NOS identifiants clients (web, Android, iOS : config
 *   services.google.client_id + services.google.mobile_client_ids) ;
 * - expiration (marge d'horloge de 60 s) ;
 * - e-mail présent. Qu'il soit vérifié par Google (email_verified) est
 *   renvoyé, pas exigé : le contrôleur décide (MOBILE-DECISIONS §27).
 *
 * Erreurs : GoogleIdTokenException ('not_configured', 'unavailable', 'invalid').
 */
class GoogleIdTokenVerifier
{
    public const CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    public const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** @return list<string> */
    public static function audiences(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('services.google.client_id'),
            ...(array) config('services.google.mobile_client_ids', []),
        ])));
    }

    /**
     * @return array{sub: string, email: string, email_verified: bool, name: ?string, picture: ?string}
     */
    public function verify(string $idToken): array
    {
        $audiences = self::audiences();
        if ($audiences === []) {
            throw new GoogleIdTokenException('not_configured');
        }

        try {
            $claims = (new JwksTokenDecoder(self::CERTS_URL))->decode($idToken);
        } catch (JwksTokenException $e) {
            throw new GoogleIdTokenException($e->getMessage());
        }

        $aud = $claims['aud'] ?? null;
        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || ! is_string($aud) || ! in_array($aud, $audiences, true)
            || ! isset($claims['exp'])
            || empty($claims['sub']) || empty($claims['email'])) {
            throw new GoogleIdTokenException('invalid');
        }

        $verified = $claims['email_verified'] ?? false;

        return [
            'sub' => (string) $claims['sub'],
            'email' => (string) $claims['email'],
            'email_verified' => $verified === true || $verified === 'true',
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
            'picture' => isset($claims['picture']) ? (string) $claims['picture'] : null,
        ];
    }
}
