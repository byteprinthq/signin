<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** Passkeys: signing in with one, and a person's own list of them. */
final class PasskeyController
{
    private const string ASKED = 'signin.passkey';

    private const int SECONDS = 300;

    public function __construct(private readonly People $people) {}

    /**
     * What the browser needs to sign somebody in. It does not ask who: the device shows the passkeys it has for this panel, and nobody learns
     * from us which accounts have some.
     */
    public function ask(Request $request): JsonResponse
    {
        if (Auth::check()) {
            throw new Problem('already_in', [], 409);
        }
        $home = self::home($request);

        return new JsonResponse(['challenge' => self::begin($request->session(), null, Attempts::path($request->input('redirect'))), 'rpId' => $home['id'], 'timeout' => self::SECONDS * 1000, 'userVerification' => 'required']);
    }

    public function enter(Request $request): JsonResponse
    {
        if (Auth::check()) {
            throw new Problem('already_in', [], 409);
        }
        $home = self::home($request);
        $session = $request->session();
        $asked = self::take($session, null);
        $credential = self::bytes($request, 'id', 1023);
        $passkey = Passkey::query()->with('user')->where('print', hash('sha256', $credential))->first();
        if ($passkey?->user === null) {
            throw new Problem('passkey_unknown', [], 403);
        }
        try {
            $said = WebAuthn::used($home, $asked['challenge'], self::bytes($request, 'client', 8192), self::bytes($request, 'device', 16384), self::bytes($request, 'signature', 2048), $passkey->public_key, $passkey->copies);
            // The device also says whose passkey this is, as far as it knows.
            if (! hash_equals($passkey->handle, Attempts::plain(self::bytes($request, 'person', 64))) || ! self::counts($passkey, $said)) {
                throw new Problem('passkey_failed');
            }
        } catch (Problem $problem) {
            Activity::event('signin:passkey.refused')->withRequestMetadata()->subject($passkey->user)->anonymous()->property(['name' => $passkey->name])->log();
            throw $problem;
        }

        return new JsonResponse(['complete' => $this->people->enterWithPasskey($session, $passkey), 'path' => $asked['path']]);
    }

    /**
     * Devices that count their signatures only ever count up. A number that was there before means that there are two of them. Passkeys that
     * are copied between devices do not count and always say nought.
     *
     * @param  array{count: int, copied: bool}  $said
     */
    private static function counts(Passkey $passkey, array $said): bool
    {
        $row = Passkey::query()->whereKey($passkey->id);
        if ($said['count'] === 0 && $passkey->sign_count === 0) {
            $row->toBase()->update(['copied' => $said['copied']]);

            return true;
        }

        return $row->where('sign_count', '<', $said['count'])->toBase()->update(['sign_count' => $said['count'], 'copied' => $said['copied']]) === 1;
    }

    /** What the browser needs to make one, for somebody who is signed in and has just proved it. */
    public function askNew(Request $request): JsonResponse
    {
        $home = self::home($request);
        $user = $request->user();
        AccountController::confirm($request, $user);
        $mine = Passkey::query()->where('user_id', $user->id)->get();
        if ($mine->count() >= Passkey::MOST) {
            throw new Problem('passkey_many', ['count' => Passkey::MOST], 409);
        }
        // Chosen now, kept in the session, stored with the first passkey.
        $handle = $mine->first()?->handle ?? Attempts::random();

        return new JsonResponse([
            'challenge' => self::begin($request->session(), $user->id, '/account', $handle),
            'rp' => ['id' => $home['id'], 'name' => config()->string('app.name')],
            'user' => ['id' => $handle, 'name' => $user->username, 'displayName' => trim("$user->name_first $user->name_last") ?: $user->username],
            'pubKeyCredParams' => array_map(fn (int $algorithm): array => ['type' => 'public-key', 'alg' => $algorithm], WebAuthn::ALGORITHMS),
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'attestation' => 'none',
            'timeout' => self::SECONDS * 1000,
            // A device that has one already says so instead of making a second.
            'excludeCredentials' => $mine->filter(fn (Passkey $one): bool => $one->worksHere())->map(fn (Passkey $one): array => ['type' => 'public-key', 'id' => $one->credential, 'transports' => $one->transports])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $home = self::home($request);
        $user = $request->user();
        $asked = self::take($request->session(), $user->id);
        $name = Problem::said($request->input('name'), 60);
        $transports = array_values(array_intersect(['usb', 'nfc', 'ble', 'smart-card', 'hybrid', 'internal'], (array) $request->input('transports')));
        $made = WebAuthn::made($home, $asked['challenge'], self::bytes($request, 'client', 8192), self::bytes($request, 'attestation', 65536));
        $passkey = DB::transaction(function () use ($home, $user, $asked, $name, $transports, $made): Passkey {
            // The person is held, so that two windows cannot go over the limit or choose two handles.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $mine = Passkey::query()->where('user_id', $user->id)->get();
            if ($mine->count() >= Passkey::MOST || ($mine->isNotEmpty() && $mine->first()->handle !== $asked['handle'])) {
                throw new Problem('passkey_failed', [], 409);
            }
            try {
                return Passkey::query()->create([
                    'user_id' => $user->id, 'home' => $home['id'], 'print' => hash('sha256', $made['id']), 'credential' => Attempts::plain($made['id']), 'handle' => $asked['handle'],
                    'public_key' => $made['key'], 'sign_count' => $made['count'], 'copies' => $made['copies'], 'copied' => $made['copied'],
                    'transports' => $transports, 'name' => $name === '' ? 'Passkey' : $name, 'password_print' => hash('sha256', $user->password),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new Problem('passkey_failed', [], 409);
            }
        });
        Activity::event('signin:passkey.create')->withRequestMetadata()->subject($user)->property(['name' => $passkey->name])->log();
        Letter::send($user->email, 'passkey', [], $user->language);

        return new JsonResponse([], 201);
    }

    /** Works while passkeys are switched off as well: what is there can always be taken away. */
    public function delete(Request $request, int $passkey): JsonResponse
    {
        $user = $request->user();
        AccountController::confirm($request, $user, fn (): bool => Passkey::query()->where('user_id', $user->id)->whereKey($passkey)->exists() ?: abort(404));
        $gone = DB::transaction(function () use ($user, $passkey): Passkey {
            $one = Passkey::query()->where('user_id', $user->id)->findOrFail($passkey);
            // One from an earlier address of the panel opens nothing, so nothing is lost with it.
            $one->worksHere() && People::mustKeepAWay($user, passkey: $passkey);
            $one->delete();

            return $one;
        });
        Activity::event('signin:passkey.delete')->withRequestMetadata()->subject($user)->property(['name' => $gone->name])->log();

        return new JsonResponse([], 204);
    }

    /** @return array{id: string, origin: string} */
    private static function home(Request $request): array
    {
        if (! Settings::passkeys()) {
            throw new Problem('passkeys_off', [], 404);
        }
        GuestController::mustBeAtHome($request);

        return WebAuthn::home(config()->string('app.url')) ?? throw new Problem('passkeys_off', [], 404);
    }

    private static function begin(Session $session, ?int $user, string $path, ?string $handle = null): string
    {
        $challenge = Attempts::random();
        $session->put(self::ASKED, ['challenge' => $challenge, 'user' => $user, 'path' => $path, 'handle' => $handle, 'since' => time()]);

        return $challenge;
    }

    /** The question this is an answer to. It is gone afterwards, whatever comes of the answer. @return array{challenge: string, user: int|null, path: string, handle: string|null, since: int} */
    private static function take(Session $session, ?int $user): array
    {
        $asked = $session->pull(self::ASKED);
        if (! is_array($asked) || $asked['user'] !== $user || $asked['since'] < time() - self::SECONDS - 30
            // Two answers at the same moment both still see it in the session.
            || ! Cache::add('signin:used:'.hash('sha256', $asked['challenge']), 1, self::SECONDS + 90)) {
            throw new Problem('passkey_old');
        }

        return $asked;
    }

    private static function bytes(Request $request, string $name, int $most): string
    {
        $text = $request->input($name);
        $good = is_string($text) && strlen($text) <= $most * 4 / 3 + 4 && preg_match('/^[A-Za-z0-9_-]+$/D', $text) === 1;
        $bytes = $good ? base64_decode(strtr($text, '-_', '+/'), true) : false;

        return $bytes !== false && strlen($bytes) <= $most ? $bytes : throw new Problem('passkey_failed');
    }
}
