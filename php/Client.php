<?php

declare(strict_types=1);

namespace Signin;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Talks to one provider: where to send people, and who came back. */
final class Client
{
    private const int KEEP = 3600;

    public function __construct(private readonly Provider $provider) {}

    /** @param array{state: string, verifier: string, nonce: string} $attempt */
    public function signInAddress(array $attempt): string
    {
        if ($this->provider->kind === 'steam') {
            $address = Steam::signInAddress($this->provider->address('home'), Provider::redirect($this->provider->slug), $attempt['state']);
            Outside::check(Steam::endpoint($this->provider->address('home')));

            return $address;
        }
        $address = $this->endpoint('authorize');
        $query = http_build_query(array_filter([
            'client_id' => $this->provider->client_id,
            'redirect_uri' => Provider::redirect($this->provider->slug),
            'response_type' => 'code',
            'scope' => implode(' ', $this->provider->scopes()),
            'state' => $attempt['state'],
            'nonce' => $this->provider->speaksOpenId() ? $attempt['nonce'] : '',
            'code_challenge' => Attempts::challenge($attempt['verifier']),
            'code_challenge_method' => 'S256',
            // Twitch puts only the bare number into its ID token unless it is asked for more.
            'claims' => $this->provider->kind === 'twitch' ? json_encode(['id_token' => ['preferred_username' => null] + ($this->provider->wantsEmail() ? ['email' => null, 'email_verified' => null] : [])], JSON_THROW_ON_ERROR) : '',
        ], fn (string $value): bool => $value !== ''), encoding_type: PHP_QUERY_RFC3986);

        return $address.(str_contains($address, '?') ? '&' : '?').$query;
    }

    /** The names a provider may give itself, when it has one. @return list<string> */
    public function issuers(): array
    {
        if (! $this->provider->speaksOpenId()) {
            return [];
        }

        // Google leaves the https away in some of its answers and says so in its guide.
        return $this->provider->kind === 'google' ? ['https://accounts.google.com', 'accounts.google.com'] : [$this->document()['issuer']];
    }

    /** Is this the name the provider gives itself in the answer (RFC 9207)? */
    public function isIssuer(string $issuer): bool
    {
        return $this->provider->kind === 'microsoft'
            ? Microsoft::mayBe($this->provider->address('login'), $this->document()['issuer'], $issuer)
            : in_array($issuer, $this->issuers(), true);
    }

    /** Steam's way: the answer stands in the address, and Steam says whether it is its own. */
    public function steam(string $query, string $state): Identity
    {
        $home = $this->provider->address('home');
        $fields = Steam::fields($query);
        $person = Steam::read($fields, $home, Provider::redirect($this->provider->slug), $state, time());
        // Never the same answer twice, whatever Steam would say to that.
        if (! Cache::add('signin:steam:'.hash('sha256', $fields['response_nonce']), 1, 900)) {
            throw new Problem('steam_old');
        }
        $address = Steam::endpoint($home);
        $answer = $this->ask($address, fn (PendingRequest $request): Response => $request->withHeaders(['Accept' => 'text/plain'])->asForm()->post($address, Steam::question($fields)));
        if (! $answer->successful()) {
            throw new Problem('bad_status', ['address' => $address, 'status' => $answer->status()]);
        }
        if (! Steam::confirms($answer->body())) {
            throw new Problem('steam_refused');
        }

        return new Identity($person, '', '', null, false);
    }

    /** Exchanges the code and asks who it is. The tokens are not kept. */
    public function identity(string $code, string $verifier, string $nonce): Identity
    {
        $tokens = $this->exchange($code, $verifier);
        $access = $tokens['access_token'] ?? null;
        if (! is_string($access) || $access === '') {
            throw new Problem('no_token');
        }

        return match ($this->provider->kind) {
            'zrzur' => $this->zrzur($access),
            'github' => $this->github($access),
            'oauth' => $this->plain($access),
            default => $this->openId($tokens, $access, $nonce),
        };
    }

    /**
     * Everything that can be found out without a person: addresses, keys, and whether the provider knows this client.
     *
     * @return list<array{tone: string, why: string, names: array<string, string|int>}>
     */
    public function examine(): array
    {
        if ($this->provider->kind === 'steam') {
            return $this->examineSteam();
        }
        $found = [];
        $try = function (Closure $look) use (&$found): bool {
            try {
                foreach ($look() as [$tone, $why, $names]) {
                    $found[] = ['tone' => $tone, 'why' => $why, 'names' => $names];
                }

                return true;
            } catch (Problem $problem) {
                $found[] = ['tone' => 'bad', 'why' => $problem->why, 'names' => $problem->names];

                return false;
            }
        };

        if ($this->provider->speaksOpenId()) {
            Cache::forget($this->cacheKey('document'));
            Cache::forget($this->cacheKey('keys'));
            $try(function (): array {
                $document = $this->document();
                $methods = $document['code_challenge_methods_supported'] ?? null;
                $lines = [['good', 'found_document', ['issuer' => $document['issuer']]]];
                if (! is_array($methods) || ! in_array('S256', $methods, true)) {
                    $lines[] = ['unsure', 'found_no_pkce', []];
                }

                return $lines;
            }) && $try(fn (): array => [['good', 'found_keys', ['count' => IdToken::usable($this->keys())]]]);
        }
        if ($found === [] || end($found)['tone'] !== 'bad') {
            $try(fn (): array => [$this->probe()]) && $try(fn (): array => [$this->door()]);
        }

        return $found;
    }

    /** There is no client and nothing to register, so all there is to know is whether Steam is there and still names the address we use. */
    private function examineSteam(): array
    {
        $home = $this->provider->address('home');
        try {
            $answer = $this->ask("$home/openid/", fn (PendingRequest $request): Response => $request->withHeaders(['Accept' => 'application/xrds+xml'])->get("$home/openid/"));
            if (! $answer->successful() || ! str_contains($answer->body(), '<URI>'.Steam::endpoint($home).'</URI>')) {
                throw new Problem('steam_changed', ['status' => $answer->status()]);
            }
        } catch (Problem $problem) {
            return [['tone' => 'bad', 'why' => $problem->why, 'names' => $problem->names]];
        }

        return [['tone' => 'good', 'why' => 'found_steam', 'names' => []]];
    }

    /** Offers a made up code. A provider that knows the client says the code is wrong; one that does not says the client is wrong. */
    private function probe(): array
    {
        try {
            $this->exchange('byteprint-check-'.bin2hex(random_bytes(12)), Attempts::random());
        } catch (Problem $problem) {
            return match (true) {
                $problem->why === 'code_refused' => ['good', 'found_client', []],
                $problem->why === 'token_refused' => ['unsure', 'found_unclear', $problem->names],
                default => throw $problem,
            };
        }

        return ['unsure', 'found_unclear', ['said' => '200']];
    }

    /**
     * Knocks where people are sent, as nobody, and asks not to be shown anything ("prompt=none"). A provider that knows the redirect
     * address answers by sending us back there; one that does not says so on a page of its own (OpenID Connect Core 1.0, 3.1.2.1).
     */
    private function door(): array
    {
        $later = ['unsure', 'redirect_later', []];
        // The pages of the first two answer everybody the same way until somebody has signed in; Twitch does not write about "prompt".
        if (in_array($this->provider->kind, ['zrzur', 'github', 'twitch'], true)) {
            return $later;
        }
        $address = $this->signInAddress(['state' => 'byteprint-check', 'verifier' => Attempts::random(), 'nonce' => Attempts::random()]);
        if ($this->provider->speaksOpenId()) {
            $address .= '&prompt=none';
        }
        try {
            $answer = $this->ask($address, fn (PendingRequest $request): Response => $request->withHeaders(['Accept' => 'text/html'])->get($address));
        } catch (Problem $problem) {
            // The browser of a person may reach a page that the panel does not.
            return $problem->why === 'no_answer' ? $later : throw $problem;
        }
        $to = $answer->redirect() ? $answer->header('Location') : '';
        $redirect = Provider::redirect($this->provider->slug);
        if ($to === $redirect || str_starts_with($to, $redirect.'?')) {
            parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
            $error = is_string($query['error'] ?? null) ? $query['error'] : '';

            return in_array($error, ['unauthorized_client', 'invalid_scope', 'unsupported_response_type', 'invalid_request'], true)
                ? throw new Problem('sent_back', ['said' => Problem::said(is_string($query['error_description'] ?? null) ? $query['error_description'] : $error)])
                : ['good', 'found_redirect', []];
        }
        if ($this->provider->kind === 'google') {
            [$code, $said] = self::googleSays($to);

            return match ($code) {
                null => $later,
                'invalid_client' => throw new Problem('client_refused', ['said' => $said]),
                'redirect_uri_mismatch' => throw new Problem('redirect_refused', ['said' => $said]),
                default => throw new Problem('door_refused', ['said' => $said]),
            };
        }

        // gitlab.com keeps programs away from its pages with a 403 of its own, which says nothing about us.
        if ($this->provider->kind === 'gitlab' && $answer->status() === 403) {
            return $later;
        }

        return in_array($answer->status(), [400, 401, 403, 404, 422], true) ? throw new Problem('door_refused', ['said' => $answer->status()]) : $later;
    }

    /** Google sends mistakes to a page of its own, with the reason packed into the address. @return array{?string, string} */
    private static function googleSays(string $to): array
    {
        parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
        $packed = is_string($query['authError'] ?? null) ? (string) base64_decode(strtr($query['authError'], '-_', '+/')) : '';
        if (preg_match('/^\n.([a-z_]{3,60})/s', $packed, $code) !== 1) {
            return [null, ''];
        }

        return [$code[1], preg_match('/^\n.[a-z_]+\x12(?:[\x80-\xff].|[\x00-\x7f])([\n\x20-\x7e]{10,})/s', $packed, $text) === 1 ? Problem::said($text[1]) : $code[1]];
    }

    /** @return array<string, mixed> */
    private function exchange(string $code, string $verifier): array
    {
        $address = $this->endpoint('token');
        $form = [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => Provider::redirect($this->provider->slug),
            'client_id' => $this->provider->client_id, 'code_verifier' => $verifier,
        ];
        $secret = (string) $this->provider->client_secret;
        $basic = $secret !== '' && $this->wantsBasic();
        if ($secret !== '' && ! $basic) {
            $form['client_secret'] = $secret;
        }
        $answer = $this->ask($address, function (PendingRequest $request) use ($address, $form, $basic, $secret): Response {
            // RFC 6749, 2.3.1: both are encoded as in a form first.
            return ($basic ? $request->withBasicAuth(urlencode($form['client_id']), urlencode($secret)) : $request)->asForm()->post($address, $form);
        });
        $data = $answer->json();
        $error = is_array($data) ? ($data['error'] ?? null) : null;
        if ($answer->successful() && $error === null && is_array($data)) {
            return $data;
        }
        $said = Problem::said(is_array($data) ? (is_scalar($data['error_description'] ?? null) ? html_entity_decode((string) $data['error_description'], ENT_QUOTES | ENT_HTML5) : $error ?? $data['message'] ?? '') : '') ?: $answer->status();
        throw match (true) {
            in_array($error, ['invalid_client', 'unauthorized_client', 'incorrect_client_credentials'], true), $error === null && $answer->status() === 401,
            // GitHub does not find a client it does not know.
            $this->provider->kind === 'github' && $answer->status() === 404 => new Problem('client_refused', ['said' => $said]),
            $error === 'redirect_uri_mismatch' => new Problem('redirect_refused', ['said' => $said]),
            in_array($error, ['invalid_grant', 'bad_verification_code'], true) => new Problem('code_refused', ['said' => $said]),
            ! is_array($data) => new Problem('not_json', ['address' => $address, 'status' => $answer->status()]),
            default => new Problem('token_refused', ['said' => $said]),
        };
    }

    private function zrzur(string $access): Identity
    {
        $api = $this->provider->address('api');
        try {
            $me = $this->json("$api/oauth2/@me", $access);
            $servers = null;
            if (in_array('servers.read', $this->provider->scopes(), true)) {
                $servers = array_values(array_filter(array_column($this->json("$api/oauth2/@me/servers", $access), '_id'), is_string(...)));
            }
        } finally {
            // A Zrzur sign-in would stay valid for 30 days. It is not needed any more, so it is given back.
            rescue(fn () => Outside::to("$api/oauth2/revoke", 5)->asForm()->post("$api/oauth2/revoke", array_filter([
                'token' => $access, 'client_id' => $this->provider->client_id, 'client_secret' => $this->provider->client_secret,
            ])), report: false);
        }
        $username = self::text($me, 'username');

        return new Identity($this->id($me, '_id'), self::text($me, 'display_name') ?: $username, $username, null, false, $servers);
    }

    private function github(string $access): Identity
    {
        $me = $this->json('https://api.github.com/user', $access);
        $email = null;
        if ($this->provider->wantsEmail()) {
            foreach ($this->json('https://api.github.com/user/emails', $access) as $one) {
                if (is_array($one) && ($one['primary'] ?? null) === true && ($one['verified'] ?? null) === true) {
                    $email = self::email($one['email'] ?? null);
                }
            }
        }
        $username = self::text($me, 'login');

        return new Identity($this->id($me, 'id'), self::text($me, 'name') ?: $username, $username, $email, $email !== null);
    }

    private function plain(string $access): Identity
    {
        $me = $this->json($this->endpoint('profile'), $access);
        $fields = $this->provider->fields;
        $name = self::text($me, $fields['name'] ?? '');
        $verified = ($fields['verified'] ?? '') !== '' && in_array(data_get($me, $fields['verified']), [true, 1, 'true', '1'], true);

        return new Identity($this->id($me, $fields['id'] ?? ''), $name, $name, ($fields['email'] ?? '') !== '' ? self::email(data_get($me, $fields['email'])) : null, $verified);
    }

    /** @param array<string, mixed> $tokens */
    private function openId(array $tokens, string $access, string $nonce): Identity
    {
        if (! is_string($tokens['id_token'] ?? null)) {
            throw new Problem('no_id_token');
        }
        $microsoft = $this->provider->kind === 'microsoft';
        $issuers = $this->issuers();
        if ($microsoft) {
            $said = IdToken::peek($tokens['id_token']);
            $issuers = [Microsoft::expected($this->provider->address('login'), $this->provider->tenant(), $issuers[0], $said)];
        }
        $read = fn (array $keys): array => IdToken::read(
            $tokens['id_token'], $microsoft ? Microsoft::keysFor($keys, $issuers[0], $said['tid']) : $keys, $issuers, $this->provider->client_id, $nonce, time(),
        );
        try {
            $claims = $read($this->keys());
        } catch (Problem $problem) {
            // The provider may have changed its keys since we looked.
            if ($problem->why !== 'token_key' || ! Cache::add($this->cacheKey('again'), 1, 60)) {
                throw $problem;
            }
            Cache::forget($this->cacheKey('keys'));
            $claims = $read($this->keys());
        }
        $more = $claims;
        // These two put all there is into the token, and what is not there is not known.
        $whole = $microsoft || $this->provider->kind === 'twitch';
        $missing = ! $whole && (! isset($claims['name'], $claims['preferred_username']) || ($this->provider->wantsEmail() && ! isset($claims['email'])));
        if ($missing && isset($this->document()['userinfo_endpoint'])) {
            $info = $this->json($this->document()['userinfo_endpoint'], $access);
            // Section 5.3.2: an answer about somebody else must not be used.
            if (($info['sub'] ?? null) !== $claims['sub']) {
                throw new Problem('other_person_said');
            }
            $more += $info;
            // An address and the word that it is verified always come from the same place.
            $source = isset($claims['email']) ? $claims : $info;
            $more = ['email' => $source['email'] ?? null, 'email_verified' => $source['email_verified'] ?? null] + $more;
        }
        $email = self::email($more['email'] ?? null);
        $verified = in_array($more['email_verified'] ?? null, [true, 'true'], true);
        if ($this->provider->kind === 'google' && $email !== null) {
            // Google only answers for its own addresses: gmail.com, and those of an organisation (hd).
            $verified = $verified && (str_ends_with($email, '@gmail.com') || (is_string($claims['hd'] ?? null) && str_ends_with($email, '@'.strtolower($claims['hd']))));
        }
        if ($microsoft || Microsoft::speaksFor($issuers[0])) {
            $verified = false;
        }
        $username = self::text($more, 'preferred_username') ?: self::text($more, 'nickname');

        return new Identity($microsoft ? Microsoft::person($claims) : $claims['sub'], self::text($more, 'name') ?: $username ?: (string) $email, $username, $email, $verified);
    }

    /** @return array<string, mixed> the provider's own description of itself */
    private function document(): array
    {
        return Cache::remember($this->cacheKey('document'), self::KEEP, function (): array {
            $wanted = $this->provider->describedAt();
            $address = rtrim($wanted, '/').'/.well-known/openid-configuration';
            $document = $this->json($address);
            $issuer = is_string($document['issuer'] ?? null) ? $document['issuer'] : '';
            $same = $this->provider->kind === 'microsoft'
                ? Microsoft::describes($this->provider->address('login'), $this->provider->tenant(), $issuer)
                : rtrim($issuer, '/') === rtrim($wanted, '/');
            if (! $same) {
                throw new Problem('issuer_differs', ['said' => Problem::said($issuer) ?: '?', 'wanted' => $wanted]);
            }
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
                if (! is_string($document[$name] ?? null)) {
                    throw new Problem('document_lacks', ['field' => $name]);
                }
            }
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'] as $name) {
                if (isset($document[$name])) {
                    Outside::check((string) $document[$name]);
                }
            }

            return array_intersect_key($document, array_flip([
                'issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint',
                'token_endpoint_auth_methods_supported', 'code_challenge_methods_supported', 'authorization_response_iss_parameter_supported',
            ]));
        });
    }

    /** @return list<mixed> */
    private function keys(): array
    {
        return Cache::remember($this->cacheKey('keys'), self::KEEP, function (): array {
            $keys = $this->json($this->document()['jwks_uri'])['keys'] ?? null;
            if (! is_array($keys) || IdToken::usable(array_values($keys)) === 0) {
                throw new Problem('no_keys');
            }

            return array_values($keys);
        });
    }

    public function answersWithIssuer(): bool
    {
        return $this->provider->speaksOpenId() && ($this->document()['authorization_response_iss_parameter_supported'] ?? null) === true;
    }

    private function endpoint(string $name): string
    {
        $address = match ($this->provider->kind) {
            'zrzur' => ['authorize' => $this->provider->address('app').'/oauth2/authorize', 'token' => $this->provider->address('api').'/oauth2/token'][$name],
            'github' => ['authorize' => 'https://github.com/login/oauth/authorize', 'token' => 'https://github.com/login/oauth/access_token'][$name],
            'oauth' => $this->provider->address($name),
            default => $this->document()[['authorize' => 'authorization_endpoint', 'token' => 'token_endpoint'][$name]],
        };
        Outside::check($address);

        return $address;
    }

    private function wantsBasic(): bool
    {
        if (! $this->provider->speaksOpenId()) {
            return false;
        }
        // Without a word about it, basic is what counts (OpenID Connect Discovery 1.0, 3).
        $methods = $this->document()['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];

        return ! is_array($methods) || ! in_array('client_secret_post', $methods, true);
    }

    /** @return array<mixed> */
    private function json(string $address, ?string $access = null): array
    {
        $answer = $this->ask($address, fn (PendingRequest $request): Response => ($access === null ? $request : $request->withToken($access))->get($address));
        if (! $answer->successful()) {
            throw new Problem('bad_status', ['address' => $address, 'status' => $answer->status()]);
        }
        $data = $answer->json();

        return is_array($data) ? $data : throw new Problem('not_json', ['address' => $address, 'status' => $answer->status()]);
    }

    /** @param Closure(PendingRequest): Response $send */
    private function ask(string $address, Closure $send): Response
    {
        try {
            return $send(Outside::to($address));
        } catch (Problem $problem) {
            throw $problem;
        } catch (ConnectionException|RequestException $exception) {
            // cURL's own words name the reason (refused, certificate, time); its links and our form do not belong in them.
            $said = preg_replace(['/^cURL error \d+: /', '/ \(see https?:.*$/s', '/ for https?:.*$/s'], '', $exception->getMessage());
            throw new Problem('no_answer', ['host' => (string) parse_url($address, PHP_URL_HOST), 'said' => Problem::said($said)]);
        } catch (Throwable $exception) {
            report($exception);
            throw new Problem('no_answer', ['host' => (string) parse_url($address, PHP_URL_HOST), 'said' => class_basename($exception)]);
        }
    }

    /** @param array<mixed> $data */
    private function id(array $data, string $field): string
    {
        $id = $field === '' ? null : data_get($data, $field);
        $id = is_int($id) ? (string) $id : $id;

        return is_string($id) && $id !== '' && strlen($id) <= 255 ? $id : throw new Problem('no_id', ['field' => $field]);
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $field): string
    {
        return $field === '' ? '' : Problem::said(data_get($data, $field), 80);
    }

    private static function email(mixed $email): ?string
    {
        // Plain letters only: the database takes "ä" for "a", and then two people would share an address.
        return is_string($email) && strlen($email) <= 191 && preg_match('/^[\x21-\x7e]+$/', $email) === 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? strtolower($email) : null;
    }

    private function cacheKey(string $what): string
    {
        return "signin:$what:".hash('xxh128', $this->provider->id."\n".$this->provider->describedAt().(string) $this->provider->updated_at);
    }
}
