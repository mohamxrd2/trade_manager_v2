<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Vérifie un ID token Google reçu de l'app mobile (Android ou iOS, paquet
 * google_sign_in) — https://developers.google.com/identity/sign-in/ios/backend-auth :
 *
 * - signature RS256 avec les clés publiques de Google (JWKS, mises en cache
 *   selon leur Cache-Control ; rechargées une fois si la clé est inconnue) ;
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

    private const CACHE_KEY = 'google:oauth2:v3:certs';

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

        $kid = $this->keyIdOf($idToken);
        $jwks = $this->certs();
        if (! $this->hasKey($jwks, $kid)) {
            // Rotation des clés de Google : une seule nouvelle lecture.
            $jwks = $this->certs(refresh: true);
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = 60;
        try {
            $claims = (array) JWT::decode($idToken, $this->keysOf($jwks));
        } catch (\Throwable) {
            throw new GoogleIdTokenException('invalid');
        } finally {
            JWT::$leeway = $previousLeeway;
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

    /**
     * Clés RSA du JWKS, par kid. Conversion faite ici plutôt qu'avec
     * JWK::parseKeySet de php-jwt : celui-ci code le module sans l'octet 0x00
     * de tête (entier ASN.1 négatif), que refuse OpenSSL ≥ 3 strict (testé :
     * OpenSSL 4 rejette les clés réelles de Google).
     *
     * @param  array{keys: array<int, array<string, mixed>>}  $jwks
     * @return array<string, Key>
     */
    private function keysOf(array $jwks): array
    {
        $keys = [];
        foreach ($jwks['keys'] as $jwk) {
            if (($jwk['kty'] ?? null) !== 'RSA' || ! is_string($jwk['kid'] ?? null)
                || ! is_string($jwk['n'] ?? null) || ! is_string($jwk['e'] ?? null)) {
                continue;
            }
            $keys[$jwk['kid']] = new Key(self::rsaPem($jwk['n'], $jwk['e']), 'RS256');
        }

        return $keys;
    }

    /** Clé publique RSA (SubjectPublicKeyInfo, PEM) depuis n et e en base64url. */
    public static function rsaPem(string $n, string $e): string
    {
        $int = function (string $b64): string {
            $bytes = ltrim((string) JWT::urlsafeB64Decode($b64), "\0");
            if ($bytes === '' || ord($bytes[0]) >= 0x80) {
                $bytes = "\0".$bytes; // entier positif
            }

            return "\x02".self::derLength(strlen($bytes)).$bytes;
        };
        $rsaKey = $int($n).$int($e);
        $rsaKey = "\x30".self::derLength(strlen($rsaKey)).$rsaKey;
        $bitString = "\0".$rsaKey;
        $bitString = "\x03".self::derLength(strlen($bitString)).$bitString;
        $algorithm = hex2bin('300d06092a864886f70d0101010500'); // rsaEncryption, NULL
        $spki = $algorithm.$bitString;
        $spki = "\x30".self::derLength(strlen($spki)).$spki;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function keyIdOf(string $idToken): ?string
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new GoogleIdTokenException('invalid');
        }
        $header = json_decode((string) JWT::urlsafeB64Decode($parts[0]), true);

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }

    /** @param array{keys?: array<int, array<string, mixed>>} $jwks */
    private function hasKey(array $jwks, ?string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /** @return array{keys: array<int, array<string, mixed>>} */
    private function certs(bool $refresh = false): array
    {
        if (! $refresh && is_array($cached = Cache::get(self::CACHE_KEY))) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get(self::CERTS_URL);
        } catch (\Throwable) {
            throw new GoogleIdTokenException('unavailable');
        }
        $jwks = $response->json();
        if (! $response->successful() || ! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            throw new GoogleIdTokenException('unavailable');
        }

        preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $m);
        $ttl = max(60, min((int) ($m[1] ?? 3600), 86400));
        Cache::put(self::CACHE_KEY, $jwks, $ttl);

        return $jwks;
    }
}
