<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Décode un JWT signé RS256 avec les clés publiques (JWKS) d'un fournisseur
 * d'identité — Google (ID token) et Facebook (« Limited Login » d'iOS) :
 *
 * - clés lues à l'adresse JWKS, mises en cache selon leur Cache-Control
 *   (1 min à 24 h), relues UNE fois si la clé du jeton est inconnue (rotation) ;
 * - signature et dates (exp, nbf, iat) vérifiées par php-jwt, marge d'horloge 60 s.
 *
 * Les contrôles propres au fournisseur (émetteur, audience…) restent à
 * l'appelant. Erreurs : JwksTokenException('invalid' | 'unavailable').
 */
class JwksTokenDecoder
{
    public function __construct(private readonly string $jwksUrl) {}

    /** @return array<string, mixed> */
    public function decode(string $jwt): array
    {
        $kid = $this->keyIdOf($jwt);
        $jwks = $this->jwks();
        if (! $this->hasKey($jwks, $kid)) {
            $jwks = $this->jwks(refresh: true);
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = 60;
        try {
            return (array) JWT::decode($jwt, $this->keysOf($jwks));
        } catch (\Throwable) {
            throw new JwksTokenException('invalid');
        } finally {
            JWT::$leeway = $previousLeeway;
        }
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

    private function keyIdOf(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new JwksTokenException('invalid');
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
    private function jwks(bool $refresh = false): array
    {
        $cacheKey = 'jwks:'.sha1($this->jwksUrl);
        if (! $refresh && is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get($this->jwksUrl);
        } catch (\Throwable) {
            throw new JwksTokenException('unavailable');
        }
        $jwks = $response->json();
        if (! $response->successful() || ! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            throw new JwksTokenException('unavailable');
        }

        preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $m);
        $ttl = max(60, min((int) ($m[1] ?? 3600), 86400));
        Cache::put($cacheKey, $jwks, $ttl);

        return $jwks;
    }
}
