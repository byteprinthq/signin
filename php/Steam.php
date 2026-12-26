<?php

declare(strict_types=1);

namespace Signin;

/**
 * Steam speaks OpenID 2.0, not OpenID Connect: no client, no secret, no token. It sends people back with an assertion in the address, and
 * the panel asks Steam itself whether it made that one (OpenID Authentication 2.0, 11.4.2). Everything else in the answer is only a claim
 * until then. Read: partner.steamgames.com/doc/features/auth, steamcommunity.com/dev and openid.net/specs/openid-authentication-2_0.html.
 *
 * Whoever comes back is a number and nothing else. Steam gives no e-mail address and no name, so nobody is ever found or linked by one.
 */
final class Steam
{
    public const string HOME = 'https://steamcommunity.com';

    private const string NS = 'http://specs.openid.net/auth/2.0';

    /** What the answer has to hold, and all of it has to be signed (10.1). */
    private const array SIGNED = ['op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'];

    /** How far the clock of Steam and ours may be apart. */
    private const int MINUTES = 5;

    /** The address of Steam's own description of itself, and the one address it names there. */
    public static function endpoint(string $home): string
    {
        return $home.'/openid/login';
    }

    public static function signInAddress(string $home, string $redirect, string $state): string
    {
        return self::endpoint($home).'?'.http_build_query([
            'openid.ns' => self::NS,
            'openid.mode' => 'checkid_setup',
            'openid.return_to' => self::returnTo($redirect, $state),
            'openid.realm' => Provider::home().'/',
            'openid.identity' => self::NS.'/identifier_select',
            'openid.claimed_id' => self::NS.'/identifier_select',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    private static function returnTo(string $redirect, string $state): string
    {
        return $redirect.'?state='.rawurlencode($state);
    }

    /**
     * The fields of an answer, without "openid.". Read from the address itself: PHP turns the dots into something else and keeps the
     * last of two fields with the same name, and then we could look at one while Steam is asked about the other.
     *
     * @return array<string, string>
     */
    public static function fields(string $query): array
    {
        $fields = [];
        if (strlen($query) > 8192) {
            throw new Problem('steam_field', ['field' => 'openid']);
        }
        foreach (explode('&', $query) as $part) {
            [$name, $value] = array_map(urldecode(...), explode('=', $part, 2)) + [1 => ''];
            if (! str_starts_with($name, 'openid.')) {
                continue;
            }
            $name = substr($name, 7);
            if (isset($fields[$name]) || preg_match('/^[a-z0-9_.]{1,40}$/', $name) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new Problem('steam_field', ['field' => Problem::said($name, 40)]);
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    /**
     * Looks at everything that can be known without asking, and gives the number of the person. It is worth nothing before Steam confirmed it.
     *
     * @param  array<string, string>  $fields
     */
    public static function read(array $fields, string $home, string $redirect, string $state, int $now): string
    {
        $wrong = fn (string $field): Problem => new Problem('steam_field', ['field' => $field]);
        if (($fields['ns'] ?? '') !== self::NS) {
            throw $wrong('ns');
        }
        match ($fields['mode'] ?? '') {
            'id_res' => null,
            'cancel', 'setup_needed' => throw new Problem('denied'),
            'error' => throw new Problem('sent_back', ['said' => Problem::said($fields['error'] ?? '') ?: 'error']),
            default => throw $wrong('mode'),
        };
        $signed = explode(',', $fields['signed'] ?? '');
        foreach (self::SIGNED as $field) {
            if (($fields[$field] ?? '') === '' || ! in_array($field, $signed, true)) {
                throw $wrong($field);
            }
        }
        // The answer of another provider would be confirmed by that provider. Only this one address counts, and it is the one we ask.
        if ($fields['op_endpoint'] !== self::endpoint($home)) {
            throw $wrong('op_endpoint');
        }
        if (! hash_equals(self::returnTo($redirect, $state), $fields['return_to'])) {
            throw $wrong('return_to');
        }
        if (preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)Z[\x21-\x7e]{0,235}$/', $fields['response_nonce'], $made) !== 1) {
            throw $wrong('response_nonce');
        }
        if (abs($now - (int) strtotime($made[1].' UTC')) > self::MINUTES * 60) {
            throw new Problem('steam_old');
        }

        return $fields['claimed_id'] === $fields['identity'] ? self::number($fields['claimed_id'], $home) : throw $wrong('identity');
    }

    /** One page of Valve writes these addresses with http, the other with https. Behind them is the same number. */
    private static function number(string $claimed, string $home): string
    {
        $host = preg_quote((string) preg_replace('#^https?://#', '', $home), '#');
        // A person: universe 1 (public), type 1 (individual), instance 1 stand in the upper half of the number.
        if (preg_match("#^https?://$host/openid/id/([1-9]\d{16})$#D", $claimed, $found) !== 1 || ((int) $found[1]) >> 32 !== 0x01100001) {
            throw new Problem('steam_field', ['field' => 'claimed_id']);
        }

        return $found[1];
    }

    /** @param array<string, string> $fields @return array<string, string> exact copies of all fields but the mode (11.4.2.1) */
    public static function question(array $fields): array
    {
        $form = [];
        foreach (['mode' => 'check_authentication'] + $fields as $name => $value) {
            $form["openid.$name"] = $value;
        }

        return $form;
    }

    /** Lines of "name:value" (4.1.1). Only a plain "is_valid:true", said once, is a yes. */
    public static function confirms(string $answer): bool
    {
        $lines = explode("\n", rtrim($answer, "\n"));
        $said = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'is_valid:')));

        return $said === ['is_valid:true'] && in_array('ns:'.self::NS, $lines, true);
    }
}
