<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;

/** Everybody who was sent to a provider and has not come back yet. Kept in the session of the browser that left. */
final class Attempts
{
    private const string KEY = 'signin.attempts';

    private const int SECONDS = 600;

    /** @return array{state: string, verifier: string, nonce: string} */
    public static function begin(Session $session, Provider $provider, string $purpose, ?int $user, string $path): array
    {
        $new = ['state' => self::random(), 'verifier' => self::random(), 'nonce' => self::random()];
        $all = self::open($session);
        $all[hash('sha256', $new['state'])] = [
            'provider' => $provider->id, 'purpose' => $purpose, 'user' => $user, 'path' => $path,
            'verifier' => $new['verifier'], 'nonce' => $new['nonce'], 'since' => time(),
        ];
        $session->put(self::KEY, array_slice($all, -5, null, true));

        return $new;
    }

    /**
     * The attempt this state belongs to. It is gone afterwards.
     *
     * @return array{provider: int, purpose: string, user: int|null, path: string, verifier: string, nonce: string, since: int}
     */
    public static function take(Session $session, string $state, Provider $provider): array
    {
        $key = hash('sha256', $state);
        $all = self::open($session);
        $attempt = $all[$key] ?? null;
        unset($all[$key]);
        $session->put(self::KEY, $all);
        // The second line stops two answers at the same moment, which both still see the attempt in the session.
        if ($attempt === null || $attempt['provider'] !== $provider->id || ! Cache::add("signin:used:$key", 1, self::SECONDS + 60)) {
            throw new Problem('expired');
        }

        return $attempt;
    }

    /** A path inside this panel, or the start page. */
    public static function path(mixed $path): string
    {
        $good = is_string($path) && strlen($path) <= 2000 && preg_match('#^/(?![/\\\\])[^\\\\\x00-\x20\x7f]*$#D', $path) === 1
            && preg_match('#^/(auth|extensions)(/|$|\?)#i', $path) !== 1;

        return $good ? $path : '/';
    }

    public static function challenge(string $verifier): string
    {
        return self::plain(hash('sha256', $verifier, true));
    }

    public static function random(): string
    {
        return self::plain(random_bytes(32));
    }

    /** Bytes as text that fits into addresses (base64url). */
    public static function plain(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> */
    private static function open(Session $session): array
    {
        return array_filter((array) $session->get(self::KEY, []), fn (mixed $one): bool => is_array($one) && $one['since'] > time() - self::SECONDS);
    }
}
