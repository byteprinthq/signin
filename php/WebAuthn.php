<?php

declare(strict_types=1);

namespace Signin;

use phpseclib3\Crypt\EC\PublicKey as EcKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey as RsaKey;
use Throwable;

/**
 * Checks what a browser says about a passkey: w3.org/TR/webauthn-3, 7.1 (a new one) and 7.2 (signing in). The panel has nothing of the kind and
 * ships no library for it. The arithmetic is done by phpseclib, which it does ship.
 *
 * What a device says about its own make (attestation) is not asked for and not looked at.
 */
final class WebAuthn
{
    /** COSE numbers of the signatures we take: EdDSA, ES256, RS256. */
    public const array ALGORITHMS = [-8, -7, -257];

    private const int PRESENT = 0x01;

    private const int VERIFIED = 0x04;

    private const int MAY_BE_COPIED = 0x08;

    private const int IS_COPIED = 0x10;

    private const int HOLDS_KEY = 0x40;

    private const int HOLDS_MORE = 0x80;

    /**
     * The name passkeys of this panel are bound to and the one address they work at. Null where browsers offer none: they want https and a name,
     * not a number. On one's own computer "localhost" is enough.
     *
     * @return array{id: string, origin: string}|null
     */
    public static function home(string $address): ?array
    {
        $parts = parse_url(strtolower($address));
        $host = $parts['host'] ?? '';
        $scheme = $parts['scheme'] ?? '';
        $local = $host === 'localhost' || str_ends_with($host, '.localhost');
        if (preg_match('/^[a-z0-9.-]*[a-z][a-z0-9-]*$/D', $host) !== 1 || (! $local && ($scheme !== 'https' || ! str_contains($host, '.'))) || ! in_array($scheme, ['https', 'http'], true)) {
            return null;
        }
        $port = $parts['port'] ?? null;

        return ['id' => $host, 'origin' => "$scheme://$host".($port === null || $port === ['https' => 443, 'http' => 80][$scheme] ? '' : ":$port")];
    }

    /**
     * A new passkey.
     *
     * @param  array{id: string, origin: string}  $home
     * @return array{id: string, key: string, count: int, copies: bool, copied: bool}
     */
    public static function made(array $home, string $challenge, string $client, string $attestation): array
    {
        self::checkClient($home, 'webauthn.create', $challenge, $client);
        $object = Cbor::whole($attestation);
        $said = self::checkDevice($home, is_array($object) && is_string($object['authData'] ?? null) ? $object['authData'] : '');

        return ['id' => $said['id'] ?? throw new Problem('passkey_failed'), 'key' => $said['key']] + $said;
    }

    /**
     * Somebody signs in with a passkey we know. Gives the new number of its counter.
     *
     * @param  array{id: string, origin: string}  $home
     * @return array{count: int, copied: bool}
     */
    public static function used(array $home, string $challenge, string $client, string $device, string $signature, string $key, bool $copies): array
    {
        self::checkClient($home, 'webauthn.get', $challenge, $client);
        $said = self::checkDevice($home, $device);
        // Whether it may be copied to other devices is settled when it is made (6.1.3).
        if ($said['copies'] !== $copies || ! self::signed($device.hash('sha256', $client, true), $signature, $key)) {
            throw new Problem('passkey_failed');
        }

        return ['count' => $said['count'], 'copied' => $said['copied']];
    }

    /** What the browser says it was asked, and on which page. @param array{id: string, origin: string} $home */
    private static function checkClient(array $home, string $type, string $challenge, string $client): void
    {
        $said = strlen($client) <= 8192 ? json_decode($client, true, 8) : null;
        if (! is_array($said) || ($said['type'] ?? '') !== $type
            || ! is_string($said['challenge'] ?? null) || ! hash_equals($challenge, $said['challenge'])
            || ($said['origin'] ?? '') !== $home['origin']
            // Never from inside somebody else's page.
            || ($said['crossOrigin'] ?? false) !== false || isset($said['topOrigin'])) {
            throw new Problem('passkey_failed');
        }
    }

    /**
     * What the device says (6.1).
     *
     * @param  array{id: string, origin: string}  $home
     * @return array{count: int, copies: bool, copied: bool, id?: string, key?: string}
     */
    private static function checkDevice(array $home, string $device): array
    {
        if (strlen($device) < 37 || strlen($device) > 16384 || ! hash_equals(hash('sha256', $home['id'], true), substr($device, 0, 32))) {
            throw new Problem('passkey_failed');
        }
        $flags = ord($device[32]);
        $has = fn (int $flag): bool => ($flags & $flag) !== 0;
        // Somebody has to be there and to have shown the device who they are: with a finger, a face or a PIN.
        if (! $has(self::PRESENT) || ! $has(self::VERIFIED) || ($has(self::IS_COPIED) && ! $has(self::MAY_BE_COPIED))) {
            throw new Problem('passkey_failed');
        }
        $said = ['count' => unpack('N', $device, 33)[1], 'copies' => $has(self::MAY_BE_COPIED), 'copied' => $has(self::IS_COPIED)];
        $rest = substr($device, 37);
        if ($has(self::HOLDS_KEY)) {
            $length = strlen($rest) >= 18 ? unpack('n', $rest, 16)[1] : 0;
            if ($length < 1 || $length > 1023 || strlen($rest) < 18 + $length) {
                throw new Problem('passkey_failed');
            }
            $said['id'] = substr($rest, 18, $length);
            $rest = substr($rest, 18 + $length);
            [$key, $taken] = Cbor::first($rest);
            $said['key'] = self::key($key);
            $rest = substr($rest, $taken);
        }
        if ($has(self::HOLDS_MORE) ? ! is_array(Cbor::whole($rest)) : $rest !== '') {
            throw new Problem('passkey_failed');
        }

        return $said;
    }

    /** A key as COSE writes it (RFC 9053), as the JWK phpseclib reads. */
    private static function key(mixed $key): string
    {
        $bytes = fn (int $name, int $least, int $most): string => is_string($key[$name] ?? null) && strlen($key[$name]) >= $least && strlen($key[$name]) <= $most
            ? rtrim(strtr(base64_encode($key[$name]), '+/', '-_'), '=') : throw new Problem('passkey_failed');
        $jwk = match (is_array($key) ? [$key[1] ?? null, $key[3] ?? null] : null) {
            [2, -7] => ($key[-1] ?? null) === 1 ? ['kty' => 'EC', 'crv' => 'P-256', 'x' => $bytes(-2, 32, 32), 'y' => $bytes(-3, 32, 32)] : null,
            [1, -8] => ($key[-1] ?? null) === 6 ? ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => $bytes(-2, 32, 32)] : null,
            [3, -257] => ['kty' => 'RSA', 'n' => $bytes(-1, 256, 1024), 'e' => $bytes(-2, 1, 4)],
            default => null,
        };
        if ($jwk === null) {
            throw new Problem('passkey_failed');
        }
        $text = json_encode($jwk, JSON_THROW_ON_ERROR);
        // Not stored unless it can be read: a point that is not on the curve, for one, is no key.
        self::load($text);

        return $text;
    }

    private static function load(string $key): EcKey|RsaKey
    {
        try {
            $public = PublicKeyLoader::loadPublicKey($key);
        } catch (Throwable) {
            throw new Problem('passkey_failed');
        }

        return $public instanceof EcKey || ($public instanceof RsaKey && $public->getLength() >= 2048) ? $public : throw new Problem('passkey_failed');
    }

    private static function signed(string $text, string $signature, string $key): bool
    {
        $public = self::load($key);
        try {
            return match (true) {
                $public instanceof RsaKey => $public->withHash('sha256')->withPadding(RSA::SIGNATURE_PKCS1)->verify($text, $signature),
                $public->getCurve() === 'Ed25519' => strlen($signature) === 64 && $public->verify($text, $signature),
                default => $public->withHash('sha256')->withSignatureFormat('ASN1')->verify($text, $signature),
            };
        } catch (Throwable) {
            return false;
        }
    }
}
