<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Unique;
use Pterodactyl\Actions\Users\CreateUser;
use Pterodactyl\Contracts\Users\CompletesLogins;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;
use Throwable;

/** The way to a provider and back, and the last question to new people without a confirmed address. */
final class GuestController
{
    private const string MESSAGE = 'signin.message';

    private const string PERSON = 'signin.person';

    private const string TESTED = 'signin.tested';

    private const int PERSON_SECONDS = 1800;

    private const int CODE_SECONDS = 900;

    public function __construct(private readonly People $people) {}

    public function go(Request $request, string $slug): JsonResponse
    {
        if (Auth::check()) {
            throw new Problem('already_in', [], 409);
        }

        return self::leave($request, self::provider($slug), 'login', null, Attempts::path($request->input('redirect')));
    }

    /** Providers send people to the panel's own address, and passkeys belong to it. Somebody here under another name would not be known there. */
    public static function mustBeAtHome(Request $request): void
    {
        $home = config()->string('app.url');
        if (strtolower($request->getHost()) !== strtolower((string) parse_url($home, PHP_URL_HOST))) {
            throw new Problem('wrong_host', ['address' => $home]);
        }
    }

    /** Sends the browser off. Also used by the account page and by the owner's test. */
    public static function leave(Request $request, Provider $provider, string $purpose, ?int $user, string $path): JsonResponse
    {
        self::mustBeAtHome($request);
        $client = new Client($provider);
        try {
            $client->signInAddress(['state' => '-', 'verifier' => '-', 'nonce' => '-']);
        } catch (Problem $problem) {
            self::remember($provider, $problem);
            throw $purpose === 'test' ? $problem : new Problem('provider_failed', ['provider' => $provider->label], 502);
        }

        return new JsonResponse(['url' => $client->signInAddress(Attempts::begin($request->session(), $provider, $purpose, $user, $path))]);
    }

    public function back(Request $request, string $slug): RedirectResponse
    {
        $session = $request->session();
        $attempt = null;
        $provider = null;
        try {
            $provider = Provider::query()->where('slug', $slug)->first() ?? throw new Problem('expired');
            $attempt = Attempts::take($session, self::query($request, 'state'), $provider);
            if (! $provider->enabled && $attempt['purpose'] !== 'test') {
                throw new Problem('provider_off', ['provider' => $provider->label]);
            }
            if ($attempt['purpose'] === 'login' ? Auth::check() : Auth::id() !== $attempt['user']) {
                throw new Problem($attempt['purpose'] === 'login' ? 'already_in' : 'other_person', ['provider' => $provider->label]);
            }
            $identity = $this->who($request, $provider, $attempt);

            return match ($attempt['purpose']) {
                'login' => $this->login($session, $provider, $identity, $attempt['path']),
                'link' => $this->link($session, $provider, $identity),
                default => $this->tested($session, $identity),
            };
        } catch (Problem $problem) {
            return $this->failed($session, $provider, $attempt['purpose'] ?? 'login', $attempt['path'] ?? '/', $problem);
        } catch (DisplayException $exception) {
            // The panel or another extension said no, in words meant for the person.
            return $this->failed($session, $provider, $attempt['purpose'] ?? 'login', $attempt['path'] ?? '/', new Problem('panel_refused', ['said' => Problem::said($exception->getMessage(), 300)]));
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed($session, $provider, $attempt['purpose'] ?? 'login', $attempt['path'] ?? '/', new Problem('broken'));
        }
    }

    /** What happened on the way back. A message is told once. */
    public function state(Request $request, CompletesLogins $logins): JsonResponse
    {
        $session = $request->session();
        $person = Auth::check() ? null : self::person($session);
        $tested = $session->get(self::TESTED);
        $session->forget(self::TESTED);

        return (new JsonResponse([
            'message' => $session->pull(self::MESSAGE),
            // The panel's own second step. This word is worth nothing outside the session it was made in.
            'checkpoint' => Auth::check() ? null : $logins->pendingCheckpoint()?->token,
            'person' => $person === null ? null : [...self::claim($person), 'provider' => $person['provider']->label, 'name' => People::called($person['identity']), 'email' => $person['sent'] ?? $person['identity']->email ?? '', 'sent' => isset($person['sent']), 'domains' => $person['provider']->rule('domains')],
            'tested' => is_array($tested) && $request->user()?->root_admin ? $tested : null,
        ]))->header('Cache-Control', 'no-store');
    }

    /**
     * A new person gives an address. The answer never tells whether somebody here has it already; the letter does.
     * Somebody who is about to be linked gets another code at the address they already have.
     */
    public function email(Request $request): JsonResponse
    {
        $session = $request->session();
        $person = self::person($session) ?? throw new Problem('expired');
        if (isset($person['user'])) {
            self::sendCode($person['id'], $person['sent'], 'confirm', $person['provider']);

            return new JsonResponse(['sent' => true]);
        }
        $email = Validator::validate(
            ['email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : null],
            ['email' => ['bail', 'required', 'string', 'regex:/^[\x21-\x7e]+$/', ...array_filter(CreateUser::rules()['email'], fn (mixed $rule): bool => $rule !== 'required' && ! $rule instanceof Unique)]],
        )['email'];
        People::domainMayJoin($person['provider'], $email);
        self::sendCode($person['id'], $email, User::query()->where('email', $email)->exists() ? 'taken' : 'code', $person['provider']);
        $session->put(self::PERSON.'.sent', $email);

        return new JsonResponse(['sent' => true]);
    }

    private static function sendCode(string $person, string $email, string $kind, Provider $provider): void
    {
        Limits::take("signin-mail-person:$person", 4, 3600);
        Limits::take('signin-mail-ip:'.request()->ip(), 15, 3600);
        Limits::take('signin-mail-to:'.hash('sha256', $email), 4, 3600);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::codeKey($person), ['email' => $email, 'code' => $kind === 'taken' ? null : self::print($person, $code)], self::CODE_SECONDS);
        RateLimiter::clear("signin-code:$person");
        Letter::send($email, $kind, ['provider' => $provider->label] + ($kind === 'taken' ? [] : ['code' => $code]));
    }

    public function code(Request $request): JsonResponse
    {
        $session = $request->session();
        $person = self::person($session) ?? throw new Problem('expired');
        $code = $request->input('code');
        $code = (string) preg_replace('/\D+/', '', is_scalar($code) ? (string) $code : '');
        $password = $request->input('password');

        // One at a time, so that two clicks do not make two accounts and guesses are counted.
        [$user, $how] = Cache::lock(self::codeKey($person['id']).':lock', 20)->block(10, fn (): array => isset($person['user'])
            ? [$this->claimed($person, $code, is_string($password) ? $password : ''), 'email']
            : $this->joined($person, $code));
        $session->forget(self::PERSON);

        return new JsonResponse(['complete' => $this->people->enter($session, $person['provider'], $person['identity'], $user, $how), 'path' => $person['path']]);
    }

    /** @return array{User, string} */
    private function joined(array $person, string $code): array
    {
        $email = $this->checkCode($person['id'], $code);
        Cache::forget(self::codeKey($person['id']));

        return $this->people->join($person['provider'], $person['identity'], $email);
    }

    /** Somebody whose e-mail address belongs to an account here. Looks at everything again, because it may have changed since. */
    private function claimed(array $person, string $code, string $password): User
    {
        $provider = $person['provider'];
        $user = User::query()->find($person['user']);
        if ($user === null || strtolower($user->email) !== $person['sent'] || ! $provider->rule('link_by_email')) {
            throw new Problem('link_by_hand', ['provider' => $provider->label], 409);
        }
        People::mustNotBeGone($provider, $person['identity']);
        People::mayLinkByEmail($provider, $user);
        if (! People::isProven($user)) {
            $this->checkCode($person['id'], $code);
            People::checkPassword($user, $password);
            Cache::forget(self::codeKey($person['id']));
        }

        return $user;
    }

    /** Gives the address the code was sent to. */
    private function checkCode(string $person, string $code): string
    {
        $key = self::codeKey($person);
        $waiting = Cache::get($key);
        if (! is_array($waiting)) {
            throw new Problem('code_old');
        }
        if (RateLimiter::hit("signin-code:$person", self::CODE_SECONDS) > 5) {
            Cache::forget($key);
            throw new Problem('code_old');
        }
        if ($waiting['code'] === null || ! hash_equals($waiting['code'], self::print($person, $code))) {
            throw new Problem('code_wrong');
        }

        return $waiting['email'];
    }

    /** The owner's own picture of a provider. Always a PNG, whatever anybody says it is. */
    public function mark(string $slug): Response
    {
        $mark = Provider::query()->where('slug', $slug)->value('mark') ?? abort(404);

        return new Response((string) base64_decode(substr($mark, 22)), 200, [
            'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
    }

    public function forget(Request $request): JsonResponse
    {
        $request->session()->forget(self::PERSON);

        return new JsonResponse([], 204);
    }

    /** @param array{verifier: string, nonce: string} $attempt */
    private function who(Request $request, Provider $provider, array $attempt): Identity
    {
        $client = new Client($provider);
        if ($provider->kind === 'steam') {
            try {
                // The state was found in our session already. Now it also has to stand in what Steam signed.
                return $client->steam((string) $request->server('QUERY_STRING'), self::query($request, 'state'));
            } catch (Problem $problem) {
                throw $problem->why === 'denied' ? new Problem('denied', ['provider' => $provider->label]) : $problem;
            }
        }
        $issuer = self::query($request, 'iss');
        if ($provider->speaksOpenId() && ($issuer !== '' || $client->answersWithIssuer()) && ! $client->isIssuer($issuer)) {
            throw new Problem('token_issuer', ['said' => Problem::said($issuer) ?: '?', 'wanted' => $client->issuers()[0]]);
        }
        $error = self::query($request, 'error');
        if ($error !== '') {
            throw $error === 'access_denied'
                ? new Problem('denied', ['provider' => $provider->label])
                : new Problem('sent_back', ['said' => Problem::said(self::query($request, 'error_description') ?: $error)]);
        }
        $code = self::query($request, 'code');
        if ($code === '' || strlen($code) > 4096) {
            throw new Problem('no_code');
        }

        return $client->identity($code, $attempt['verifier'], $attempt['nonce']);
    }

    private function login(Session $session, Provider $provider, Identity $identity, string $path): RedirectResponse
    {
        $session->forget(self::PERSON);
        $found = $this->people->find($provider, $identity);
        [$user, $how] = $found ?? [null, 'new'];
        if ($how === 'new' || $how === 'email') {
            $person = ['id' => Attempts::random(), 'provider' => $provider->id, 'path' => $path, 'since' => time(), 'identity' => Crypt::encrypt($identity->toArray())];
            if ($user !== null) {
                $person += ['user' => $user->id, 'sent' => strtolower($user->email)];
                People::isProven($user) || self::sendCode($person['id'], $person['sent'], 'confirm', $provider);
            }
            $session->regenerate(true);
            $session->put(self::PERSON, $person);

            return self::page('/auth/login', $path);
        }
        $this->clearProblem($provider);

        return $this->people->enter($session, $provider, $identity, $user, $how) ? new RedirectResponse($path) : self::page('/auth/login', $path);
    }

    /**
     * Is this about an account that is here already, and does it still need both proofs?
     *
     * @return array{link: bool, needs: bool}
     */
    private static function claim(array $person): array
    {
        $user = isset($person['user']) ? User::query()->find($person['user']) : null;

        return ['link' => isset($person['user']), 'needs' => $user !== null && ! People::isProven($user)];
    }

    private function link(Session $session, Provider $provider, Identity $identity): RedirectResponse
    {
        $user = Auth::user();
        $mine = Link::query()->where('provider_id', $provider->id)->where('user_id', $user->id)->first();
        if ($mine !== null) {
            throw new Problem($mine->subject === $provider->subject($identity->id) ? 'link_done' : 'link_other', ['provider' => $provider->label]);
        }
        People::mayLink($provider, $identity);
        $gone = Gone::find($provider, $identity);
        if ($gone?->why === 'deleted') {
            throw new Problem('gone', ['provider' => $provider->label], 403);
        }
        People::link($provider, $identity, $user);
        $gone?->delete();
        $this->clearProblem($provider);
        Activity::event('signin:link')->withRequestMetadata()->subject($user)->property(['provider' => $provider->label, 'name' => People::called($identity)])->log();
        Letter::send($user->email, 'linked', ['provider' => $provider->label], $user->language);
        $session->put(self::MESSAGE, ['tone' => 'good', 'why' => 'linked', 'names' => ['provider' => $provider->label]]);

        return self::page('/account');
    }

    private function tested(Session $session, Identity $identity): RedirectResponse
    {
        abort_unless(Auth::user()?->root_admin === true, 403);
        $session->put(self::TESTED, ['id' => Problem::said($identity->id), 'name' => $identity->name, 'username' => $identity->username, 'email' => $identity->email, 'verified' => $identity->emailVerified, 'servers' => $identity->servers === null ? null : count($identity->servers)]);

        return self::page('/panel/signin');
    }

    private function failed(Session $session, ?Provider $provider, string $purpose, string $path, Problem $problem): RedirectResponse
    {
        if ($problem->why === 'already_in') {
            return new RedirectResponse($path);
        }
        // What went wrong between the panel and the provider is the owner's business; the person hears that it did not work.
        $technical = trans()->has("ext-signin::ui.problem.{$problem->why}") === false;
        $forPerson = $problem;
        if ($provider !== null && $technical) {
            self::remember($provider, $problem);
            $forPerson = $purpose === 'test' ? $problem : new Problem('provider_failed', ['provider' => $provider->label]);
        }
        if ($provider !== null && ! in_array($problem->why, ['expired', 'denied'], true) && $purpose !== 'test') {
            $entry = Activity::event('signin:refused')->withRequestMetadata()->property(['provider' => $provider->label, 'why' => $problem->why]);
            Auth::check() ? $entry->subject(Auth::user())->log() : $entry->anonymous()->log();
        }
        $session->put(self::MESSAGE, ['tone' => 'bad', 'why' => $forPerson->why, 'names' => (object) $forPerson->names]);

        return match ($purpose) {
            'test' => self::page('/panel/signin'),
            'link' => self::page('/account'),
            default => self::page('/auth/login', $path),
        };
    }

    private static function remember(Provider $provider, Problem $problem): void
    {
        self::quietly($provider, ['why' => $problem->why, 'names' => $problem->names, 'at' => now()->toIso8601String()]);
    }

    private function clearProblem(Provider $provider): void
    {
        if ($provider->last_problem !== null) {
            self::quietly($provider, null);
        }
    }

    /** @param array<string, mixed>|null $problem */
    private static function quietly(Provider $provider, ?array $problem): void
    {
        Provider::withoutTimestamps(fn () => $provider->forceFill(['last_problem' => $problem])->save());
    }

    /** The part behind # tells our page that there is something to ask for. */
    private static function page(string $page, string $path = '/'): RedirectResponse
    {
        return new RedirectResponse($page.($path === '/' ? '' : '?redirect='.rawurlencode($path)).'#signin');
    }

    public static function provider(string $slug): Provider
    {
        return Provider::query()->where('slug', $slug)->where('enabled', true)->first() ?? throw new Problem('provider_gone', [], 404);
    }

    /** @return array{id: string, provider: Provider, identity: Identity, path: string, sent?: string}|null */
    private static function person(Session $session): ?array
    {
        $person = $session->get(self::PERSON);
        if (! is_array($person) || $person['since'] < time() - self::PERSON_SECONDS) {
            return null;
        }
        $provider = Provider::query()->where('enabled', true)->find($person['provider']);

        return $provider === null ? null : ['provider' => $provider, 'identity' => Identity::fromArray(Crypt::decrypt($person['identity']))] + $person;
    }

    private static function query(Request $request, string $name): string
    {
        $value = $request->query($name);

        return is_string($value) ? $value : '';
    }

    private static function codeKey(string $person): string
    {
        return 'signin:code:'.hash('sha256', $person);
    }

    private static function print(string $person, string $code): string
    {
        return hash_hmac('sha256', "$person|$code", config()->string('app.key'));
    }
}
