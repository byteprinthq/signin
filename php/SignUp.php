<?php

declare(strict_types=1);

namespace Signin;

use Signup\Options;

/** The extension "Sign-up", when it is there. What its owner decided about new accounts counts here too. */
final class SignUp
{
    /** "open", "domains", "invite", "approval" or "closed"; null without that extension. */
    public static function way(): ?string
    {
        // Should it be there and not answer, nobody new comes in.
        return class_exists(Options::class) ? rescue(fn (): string => (string) Options::all()['way'], 'closed') : null;
    }

    /** May a new account be made at all? */
    public static function mayJoin(Provider $provider): void
    {
        match (self::way()) {
            null, 'open', 'domains' => null,
            'approval', 'invite' => throw new Problem('signup_first', ['provider' => $provider->label], 403),
            default => throw new Problem('signup_closed', [], 403),
        };
    }

    public static function addressMayJoin(string $email): void
    {
        if (($way = self::way()) === null) {
            return;
        }
        $options = Options::all();
        if (Options::listed($email, $options['blocked'])) {
            throw new Problem('signup_blocked', [], 403);
        }
        if ($way === 'domains' && ! Options::listed($email, $options['domains'])) {
            throw new Problem('domain_missing', ['domains' => implode(', ', $options['domains'])], 403);
        }
    }
}
