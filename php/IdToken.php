<?php

declare(strict_types=1);

namespace Signin;

use phpseclib3\Crypt\EC\PublicKey as EcKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey as RsaKey;
use Throwable;

/** Checks an ID token completely (OpenID Connect Core 1.0, 3.1.3.7) and gives back what it says. */
final class IdToken
{
    /** Signatures with a public key only. "none" and the HS kinds, where the client id's secret is the key, are never taken. */
    private const array ALGORITHMS = [
        'RS256' => 'sha256', 'RS384' => 'sha384', 'RS512' => 'sha512',
        'PS256' => 'sha256', 'PS384' => 'sha384', 'PS512' => 'sha512',
        'ES256' => 'sha256', 'ES384' => 'sha384', 'ES512' => 'sha512',
        'EdDSA' => '',
    ];

    private const array CURVES = ['ES256' => 'P-256', 'ES384' => 'P-384', 'ES512' => 'P-521', 'EdDSA' => 'Ed25519'];

    private const int LEEWAY = 60;

    /**
     * @param  list<mixed>  $keys  the provider's public keys (JWK)
     * @param  list<string>  $issuers  exact names of the issuer
     * @return array<string, mixed>
     */
    public static function read(string $token, array $keys, array $issuers, string $client, string $nonce, int $now): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 32768) {
            throw new Problem('token_shape');
        }
        $head = self::json($parts[0]);
        $claims = self::json($parts[1]);
        $signature = self::decode($parts[2]);

        $algorithm = is_string($head['alg'] ?? null) ? $head['alg'] : '';
        if (! isset(self::ALGORITHMS[$algorithm])) {
            throw new Problem('token_algorithm', ['algorithm' => Problem::said($algorithm, 20) ?: '?']);
        }
        // A header that has to be understood and is not (RFC 7515, 4.1.11).
        if (isset($head['crit'])) {
            throw new Problem('token_shape');
        }
        self::checkSignature($parts[0].'.'.$parts[1], $signature, $algorithm, $head['kid'] ?? null, $keys);

        if (! in_array($claims['iss'] ?? null, $issuers, true)) {
            throw new Problem('token_issuer', ['said' => Problem::said($claims['iss'] ?? ''), 'wanted' => $issuers[0]]);
        }
        $audience = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        $party = $claims['azp'] ?? null;
        if (! in_array($client, $audience, true) || ($party !== null && $party !== $client) || (count($audience) > 1 && $party === null)) {
            throw new Problem('token_audience');
        }
        $ends = $claims['exp'] ?? null;
        $made = $claims['iat'] ?? null;
        $from = $claims['nbf'] ?? 0;
        if (! is_numeric($ends) || ! is_numeric($made) || ! is_numeric($from)
            || $ends <= $now - self::LEEWAY || $made > $now + self::LEEWAY || $from > $now + self::LEEWAY || $made < $now - 3600) {
            throw new Problem('token_time');
        }
        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new Problem('token_nonce');
        }
        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255) {
            throw new Problem('no_id', ['field' => 'sub']);
        }

        return $claims;
    }

    /**
     * What a token says, without looking whether it is true. Only to find out which keys and which issuer it has to be checked against.
     *
     * @return array<string, mixed>
     */
    public static function peek(string $token): array
    {
        $parts = explode('.', $token);

        return count($parts) === 3 && strlen($token) <= 32768 ? self::json($parts[1]) : throw new Problem('token_shape');
    }

    /** @param list<mixed> $keys */
    public static function usable(array $keys): int
    {
        return count(array_filter($keys, fn (mixed $key): bool => array_any(array_keys(self::ALGORITHMS), fn (string $algorithm): bool => self::fits($key, $algorithm, null))));
    }

    /** @param list<mixed> $keys */
    private static function checkSignature(string $signed, string $signature, string $algorithm, mixed $kid, array $keys): void
    {
        $fitting = array_filter($keys, fn (mixed $key): bool => self::fits($key, $algorithm, $kid));
        if ($fitting === []) {
            throw new Problem('token_key');
        }
        foreach (array_slice($fitting, 0, 10) as $key) {
            try {
                if (self::verify($signed, $signature, $algorithm, $key)) {
                    return;
                }
            } catch (Throwable) {
                // A key that cannot be read fits no signature.
            }
        }
        throw new Problem('token_signature');
    }

    private static function fits(mixed $key, string $algorithm, mixed $kid): bool
    {
        if (! is_array($key) || ($key['use'] ?? 'sig') !== 'sig' || ($key['alg'] ?? $algorithm) !== $algorithm) {
            return false;
        }
        if ($kid !== null && ($key['kid'] ?? null) !== $kid) {
            return false;
        }

        return match ($algorithm[0]) {
            'R', 'P' => ($key['kty'] ?? '') === 'RSA' && is_string($key['n'] ?? null) && is_string($key['e'] ?? null),
            default => ($key['kty'] ?? '') === ($algorithm === 'EdDSA' ? 'OKP' : 'EC') && ($key['crv'] ?? '') === self::CURVES[$algorithm] && is_string($key['x'] ?? null),
        };
    }

    /** @param array<string, mixed> $key */
    private static function verify(string $signed, string $signature, string $algorithm, array $key): bool
    {
        // Only the numbers of the key: a private part or anything else in it has no business here.
        $key = array_intersect_key($key, array_flip(['kty', 'n', 'e', 'crv', 'x', 'y']));
        $public = PublicKeyLoader::loadPublicKey(json_encode($key, JSON_THROW_ON_ERROR));
        if ($public instanceof RsaKey) {
            $hash = self::ALGORITHMS[$algorithm];
            $public = $public->withHash($hash)->withMGFHash($hash)->withSaltLength((int) (((int) substr($hash, 3)) / 8))
                ->withPadding($algorithm[0] === 'P' ? RSA::SIGNATURE_PSS : RSA::SIGNATURE_PKCS1);

            return $public->getLength() >= 2048 && $public->verify($signed, $signature);
        }
        if (! $public instanceof EcKey) {
            return false;
        }

        return $algorithm === 'EdDSA'
            ? $public->verify($signed, $signature)
            : $public->withHash(self::ALGORITHMS[$algorithm])->withSignatureFormat('IEEE')->verify($signed, $signature);
    }

    private static function decode(string $text): string
    {
        $raw = preg_match('/^[A-Za-z0-9_-]+$/', $text) === 1 ? base64_decode(strtr($text, '-_', '+/'), true) : false;

        return $raw !== false ? $raw : throw new Problem('token_shape');
    }

    /** @return array<string, mixed> */
    private static function json(string $text): array
    {
        $data = json_decode(self::decode($text), true, 16);

        return is_array($data) ? $data : throw new Problem('token_shape');
    }
}
