<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Contracts\Users\CompletesLogins;
use Pterodactyl\Contracts\Users\CreatesUsers;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** Decides which account a person of a provider belongs to, and brings them in. */
final readonly class People
{
    /** In the session: who proved to be whom, until the panel really signed them in. */
    private const string PROVEN = 'signin.proven';

    /** In the session: when somebody last came in through a provider or with a passkey. */
    private const string FRESH = 'signin.fresh';

    public function __construct(private CompletesLogins $logins, private CreatesUsers $users) {}

    /**
     * The account this person may use, or null when they have to give an e-mail address for a new one first. The word says how
     * it was found. With "email" nothing is linked yet: that takes proofs.
     *
     * @return array{User, string}|null
     */
    public function find(Provider $provider, Identity $identity): ?array
    {
        self::stillBelongs($provider, $identity);
        $link = self::linkOf($provider, $identity);

        return $link?->user !== null ? [$link->user, 'linked'] : self::alone($provider, $identity, fn (): ?array => $this->meet($provider, $identity));
    }

    private static function linkOf(Provider $provider, Identity $identity): ?Link
    {
        return Link::query()->with('user')->where('provider_id', $provider->id)->where('subject', $provider->subject($identity->id))->first();
    }

    /**
     * One at a time for each person of a provider: somebody who presses twice gets one account and is in it both times.
     *
     * @param  callable(): (array{User, string}|null)  $do
     * @return array{User, string}|null
     */
    private static function alone(Provider $provider, Identity $identity, callable $do): ?array
    {
        try {
            return Cache::lock('signin-new:'.$provider->subject($identity->id), 30)->block(15, function () use ($provider, $identity, $do): ?array {
                $link = self::linkOf($provider, $identity);

                return $link?->user !== null ? [$link->user, 'linked'] : $do();
            });
        } catch (LockTimeoutException) {
            throw new Problem('too_many', [], 429);
        }
    }

    /** @return array{User, string}|null */
    private function meet(Provider $provider, Identity $identity): ?array
    {
        self::mustNotBeGone($provider, $identity);
        $email = $identity->verifiedEmail();
        $owner = $email === null ? null : self::byEmail($email);
        if ($owner !== null && $provider->rule('link_by_email')) {
            self::mayLinkByEmail($provider, $owner);
            self::domainMayJoin($provider, $email);

            return [$owner, 'email'];
        }
        $this->mayJoin($provider, $identity);
        if ($email === null) {
            return null;
        }
        if ($owner !== null) {
            throw new Problem('link_by_hand', ['provider' => $provider->label], 409);
        }

        return [$this->create($provider, $identity, $email), 'created'];
    }

    /** Asked again before every new account and link: between the first question and the code half an hour may pass. */
    public static function mustNotBeGone(Provider $provider, Identity $identity): void
    {
        $link = self::linkOf($provider, $identity);
        if ($link !== null && $link->user === null) {
            Gone::remember($link, 'deleted');
        }
        $gone = Gone::find($provider, $identity);
        if ($gone !== null) {
            throw new Problem($gone->why === 'deleted' ? 'gone' : 'unlinked', ['provider' => $provider->label], 403);
        }
    }

    /**
     * Never for people with rights over others, nor for an account that is linked to somebody else there, nor for one whose
     * owner could not prove it, because they have no password and the address is not proven.
     */
    public static function mayLinkByEmail(Provider $provider, User $user): void
    {
        if (self::isPowerful($user) || (! self::isProven($user) && ! self::hasPassword($user))
            || Link::query()->where('provider_id', $provider->id)->where('user_id', $user->id)->exists()) {
            throw new Problem('link_by_hand', ['provider' => $provider->label], 409);
        }
    }

    /**
     * Administrators, people with a role of the extension Staff, even while that is switched off, and whoever another extension
     * names: it listens for "signin.powerful" and answers true.
     */
    public static function isPowerful(User $user): bool
    {
        return $user->root_admin
            || (Schema::hasTable('staff_members') && DB::table('staff_members')->where('user_id', $user->id)->exists())
            || Event::until('signin.powerful', [$user]) === true;
    }

    /**
     * The panel lets people change their address without asking for a proof. So the address of an account says nothing about whose
     * it is, until a code sent there and the password of the account were entered together. Another address begins from nothing.
     */
    public static function isProven(User $user): bool
    {
        return DB::table('signin_proven')->where('user_id', $user->id)->value('email') === self::emailPrint($user);
    }

    private static function emailPrint(User $user): string
    {
        return hash('sha256', strtolower($user->email));
    }

    public static function checkPassword(User $user, string $password): void
    {
        if ($password === '') {
            throw new Problem('need_password', [], 403);
        }
        $key = 'signin-password:'.$user->id;
        Limits::take($key, 5, 300);
        if (! Hash::check($password, $user->password)) {
            throw new Problem('wrong_password', [], 403);
        }
        RateLimiter::clear($key);
    }

    /** The lists of domains and servers count at every sign-in, as far as the provider tells us, unless the owner switched that off. */
    public static function stillBelongs(Provider $provider, Identity $identity): void
    {
        if (! $provider->rule('again')) {
            return;
        }
        if ($identity->servers !== null) {
            self::serversMayJoin($provider, $identity);
        }
        if ($identity->verifiedEmail() !== null) {
            self::domainMayJoin($provider, $identity->verifiedEmail());
        }
    }

    /**
     * A new link is a new way in, so the lists count for it whatever the owner chose for every sign-in. An address the provider
     * does not vouch for is none. Where a provider vouches for no address at all, the list of domains is for new accounts only.
     */
    public static function mayLink(Provider $provider, Identity $identity): void
    {
        self::serversMayJoin($provider, $identity);
        if ($provider->vouches()) {
            self::domainMayJoin($provider, (string) $identity->verifiedEmail());
        }
    }

    /** May this person get a new account? */
    public function mayJoin(Provider $provider, Identity $identity): void
    {
        if (! $provider->rule('create')) {
            throw new Problem('unknown_person', ['provider' => $provider->label], 403);
        }
        SignUp::mayJoin($provider);
        self::serversMayJoin($provider, $identity);
    }

    private static function serversMayJoin(Provider $provider, Identity $identity): void
    {
        $servers = $provider->rule('servers');
        if ($provider->kind === 'zrzur' && $servers !== [] && array_intersect($servers, $identity->servers ?? []) === []) {
            throw new Problem('server_missing', ['provider' => $provider->label], 403);
        }
    }

    public static function domainMayJoin(Provider $provider, string $email): void
    {
        $domains = $provider->rule('domains');
        if ($domains !== [] && ! in_array(strtolower(substr((string) strrchr($email, '@'), 1)), $domains, true)) {
            throw new Problem('domain_missing', ['domains' => implode(', ', $domains)]);
        }
    }

    public static function byEmail(string $email): ?User
    {
        // The database compares loosely ("ä" is "a" to it). An account is only the right one when every letter is the same.
        return User::query()->where('email', $email)->get()->first(fn (User $user): bool => strtolower($user->email) === strtolower($email));
    }

    /**
     * With an address the person confirmed here.
     *
     * @return array{User, string}
     */
    public function join(Provider $provider, Identity $identity, string $email): array
    {
        return self::alone($provider, $identity, function () use ($provider, $identity, $email): array {
            self::mustNotBeGone($provider, $identity);
            $this->mayJoin($provider, $identity);

            return [$this->create($provider, $identity, $email), 'created'];
        });
    }

    private function create(Provider $provider, Identity $identity, string $email): User
    {
        self::domainMayJoin($provider, $email);
        SignUp::addressMayJoin($email);
        Limits::take('signin-new:'.request()->ip(), 10, 3600);

        return $this->make($provider, $identity, $email);
    }

    private function make(Provider $provider, Identity $identity, string $email): User
    {
        $wish = match ($provider->rule('name')) {
            'email' => (string) strstr($email, '@', true),
            'neutral' => '',
            default => $identity->username ?: $identity->name,
        };
        $user = null;
        for ($try = 1; $user === null; $try++) {
            // When somebody takes the name in the same moment, the next try sees that.
            $username = $try < 3 ? Names::free($wish, fn (string $name): bool => User::query()->where('username', $name)->exists()) : 'user-'.Names::random();
            [$first, $last] = Names::person($provider->rule('name') === 'neutral' ? $username : $identity->name, $username);
            try {
                $user = DB::transaction(function () use ($provider, $identity, $email, $username, $first, $last): User {
                    $user = $this->users->create(['email' => $email, 'username' => $username, 'name_first' => $first, 'name_last' => $last, 'root_admin' => false]);
                    DB::table('signin_accounts')->insert(['user_id' => $user->id, 'password_print' => hash('sha256', $user->password)]);
                    self::link($provider, $identity, $user);

                    return $user;
                }, 3);
            } catch (ValidationException|UniqueConstraintViolationException $exception) {
                if (self::byEmail($email) !== null) {
                    throw new Problem('link_by_hand', ['provider' => $provider->label], 409);
                }
                if ($try === 4) {
                    throw $exception;
                }
            }
        }
        Activity::event('signin:create')->withRequestMetadata()->subject($user)->actor($user)
            ->property(['provider' => $provider->label, 'name' => $identity->name, 'username' => $user->username])->log();

        return $user;
    }

    public static function link(Provider $provider, Identity $identity, User $user): Link
    {
        try {
            return Link::query()->create(['provider_id' => $provider->id, 'user_id' => $user->id, 'subject' => $provider->subject($identity->id), 'name' => self::called($identity), 'password_print' => hash('sha256', $user->password)] + self::zrzurId($provider, $identity));
        } catch (UniqueConstraintViolationException) {
            throw new Problem('link_taken', ['provider' => $provider->label], 409);
        }
    }

    /** Kept for Zrzur only, because Zrzur Bot has to know whom to write to. Of all others a hash is enough. @return array{zrzur_id?: string} */
    private static function zrzurId(Provider $provider, Identity $identity): array
    {
        return $provider->kind === 'zrzur' ? ['zrzur_id' => $identity->id] : [];
    }

    public static function called(Identity $identity): string
    {
        return Problem::said($identity->name ?: $identity->username ?: $identity->email ?: $identity->id, 80);
    }

    /** The first proof is there. The panel now signs in, or asks for its second step. */
    public function enter(Session $session, Provider $provider, Identity $identity, User $user, string $how): bool
    {
        return $this->begin($session, $user, ['provider' => $provider->id, 'how' => $how, 'identity' => Crypt::encrypt($identity->toArray())]);
    }

    /** The same with a passkey: the panel still asks for its second step where somebody has switched one on. */
    public function enterWithPasskey(Session $session, Passkey $passkey): bool
    {
        return $this->begin($session, $passkey->user, ['passkey' => $passkey->id]);
    }

    /** @param array<string, int|string> $proof */
    private function begin(Session $session, User $user, array $proof): bool
    {
        // The browser gets a new session, and the old one ends.
        $session->regenerate(true);
        $session->put(self::PROVEN, $proof + ['user' => $user->id, 'since' => time(), 'token' => null]);
        $done = false;
        try {
            $done = $this->logins->complete($user)->complete;
        } finally {
            // What was not used up right away waits for the second step that was just begun, and for no other sign-in.
            $token = $done ? null : $this->logins->pendingCheckpoint()?->token;
            $token === null ? $session->forget(self::PROVEN) : $session->put(self::PROVEN.'.token', $token);
        }

        return $done;
    }

    /** The panel signed somebody in, by whatever way. Was it the person who came through a provider or with a passkey? */
    public static function entered(User $user): void
    {
        $session = request()->hasSession() ? request()->session() : null;
        $proven = $session?->pull(self::PROVEN);
        $session?->forget(self::FRESH);
        if (! is_array($proven) || $proven['user'] !== $user->id || $proven['since'] < time() - 600) {
            return;
        }
        $token = request()->input('confirmation_token');
        if ($proven['token'] !== null && (! is_string($token) || ! hash_equals($proven['token'], $token))) {
            return;
        }
        if (isset($proven['passkey'])) {
            $passkey = Passkey::query()->where('user_id', $user->id)->find($proven['passkey']);
            if ($passkey !== null) {
                $passkey->update(['last_used_at' => now()]);
                $session->put(self::FRESH, time());
                Activity::event('signin:passkey.login')->withRequestMetadata()->subject($user)->actor($user)->property(['name' => $passkey->name])->log();
            }

            return;
        }
        $provider = Provider::query()->find($proven['provider']);
        if ($provider === null) {
            return;
        }
        $identity = Identity::fromArray(Crypt::decrypt($proven['identity']));
        if ($proven['how'] === 'email') {
            self::link($provider, $identity, $user);
            DB::table('signin_proven')->updateOrInsert(['user_id' => $user->id], ['email' => self::emailPrint($user), 'created_at' => now()]);
            Activity::event('signin:link-email')->withRequestMetadata()->subject($user)->actor($user)->property(['provider' => $provider->label, 'name' => self::called($identity)])->log();
            Letter::send($user->email, 'linked', ['provider' => $provider->label], $user->language);
        }
        Link::query()->where('provider_id', $provider->id)->where('subject', $provider->subject($identity->id))
            ->first()?->update(['last_used_at' => now(), 'name' => self::called($identity)] + self::zrzurId($provider, $identity));
        $session->put(self::FRESH, time());
        Activity::event('signin:login')->withRequestMetadata()->subject($user)->actor($user)->property(['provider' => $provider->label, 'name' => self::called($identity)])->log();
    }

    /** Did this person come in through a provider or with a passkey a moment ago? Then we need no password to believe them. */
    public static function isFresh(Session $session): bool
    {
        return Auth::check() && (int) $session->get(self::FRESH, 0) > time() - 900;
    }

    /** Does the person know a password? Accounts made here have one that nobody has ever seen. */
    public static function hasPassword(User $user): bool
    {
        $print = DB::table('signin_accounts')->where('user_id', $user->id)->value('password_print');

        return $print === null || $print !== hash('sha256', $user->password);
    }

    /** Was the password changed after something was linked? The first one somebody chooses for an account made here does not count. */
    public static function changedPassword(User $user): bool
    {
        $first = DB::table('signin_accounts')->where('user_id', $user->id)->value('password_print');

        return self::hasPassword($user) && array_any([Link::class, Passkey::class], fn (string $ways): bool => $ways::query()->where('user_id', $user->id)->whereNotNull('password_print')
            ->whereNotIn('password_print', array_filter([$first, hash('sha256', $user->password)]))->exists());
    }

    /**
     * Inside a transaction, before a link or a passkey goes: without a password somebody needs another way in. Everything of this person is held,
     * always in the same order, so that two clicks cannot take the last two ways together.
     */
    public static function mustKeepAWay(User $user, ?int $link = null, ?int $passkey = null): void
    {
        if (! self::hasOtherWay($user, $link, $passkey, true)) {
            throw new Problem('last_way', [], 409);
        }
    }

    /** Could they still come in without this link or this passkey? What is switched off or made for another address opens nothing. */
    public static function hasOtherWay(User $user, ?int $link = null, ?int $passkey = null, bool $hold = false): bool
    {
        $links = Link::query()->with('provider')->where('user_id', $user->id)->orderBy('id')->when($hold, fn ($query) => $query->lockForUpdate())->get();
        $passkeys = Passkey::query()->where('user_id', $user->id)->orderBy('id')->when($hold, fn ($query) => $query->lockForUpdate())->get();

        return self::hasPassword($user) || $links->contains(fn (Link $one): bool => $one->id !== $link && $one->provider->enabled)
            || (Settings::passkeys() && $passkeys->contains(fn (Passkey $one): bool => $one->id !== $passkey && $one->worksHere()));
    }

    /**
     * The account is gone. Whoever was linked with it does not get a new one by themself. The panel is in the middle of deleting somebody:
     * what goes wrong here is written down, stops nothing there, and does not keep the other parts from being cleaned.
     */
    public static function forget(User $user): void
    {
        rescue(fn () => Link::query()->where('user_id', $user->id)->get()->each(fn (Link $link) => rescue(fn () => Gone::remember($link, 'deleted'), fn () => rescue(fn () => $link->delete()))));
        rescue(fn () => DB::table('signin_passkeys')->where('user_id', $user->id)->delete());
        rescue(fn () => DB::table('signin_accounts')->where('user_id', $user->id)->delete());
        rescue(fn () => DB::table('signin_proven')->where('user_id', $user->id)->delete());
    }
}
