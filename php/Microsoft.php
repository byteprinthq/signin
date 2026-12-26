<?php

declare(strict_types=1);

namespace Signin;

/**
 * What is different at Microsoft (Entra ID and personal accounts). Read in December 2026 under learn.microsoft.com/en-us/entra/identity-platform:
 * v2-protocols-oidc (addresses, tenants), access-tokens ("Validate the issuer", "Validate the signing key issuer"), id-token-claims-reference
 * (tid, oid, email) and claims-validation.
 *
 * The e-mail address: "This value isn't guaranteed to be correct and is mutable over time. Never use it for authorization". Whoever runs an
 * organisation there can write any address into it. Taking it as proven gives accounts away to strangers (known as "nOAuth"), so an address
 * from Microsoft never counts as verified here, whatever else the token says about it.
 */
final class Microsoft
{
    public const string LOGIN = 'https://login.microsoftonline.com';

    /** The tenant all personal accounts belong to. */
    private const string PERSONAL = '9188040d-6c67-4c5b-b112-36a304b66dad';

    private const string GUID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    /** "common", "organizations", "consumers", the ID of a tenant or one of its domains. */
    public const string TENANT = '/^(?:common|organizations|consumers|'.self::GUID.'|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})$/D';

    /** Does the description name the issuer that belongs to this tenant? Two of the names stand for many tenants, there it is a pattern. */
    public static function describes(string $login, string $tenant, string $issuer): bool
    {
        return match (true) {
            in_array($tenant, ['common', 'organizations'], true) => $issuer === self::issuer($login, '{tenantid}'),
            $tenant === 'consumers' => $issuer === self::issuer($login, self::PERSONAL),
            preg_match('/^'.self::GUID.'$/D', $tenant) === 1 => $issuer === self::issuer($login, $tenant),
            default => self::tenantOf($login, $issuer) !== null,
        };
    }

    private static function issuer(string $login, string $tenant): string
    {
        return "$login/$tenant/v2.0";
    }

    private static function tenantOf(string $login, string $issuer): ?string
    {
        return preg_match('#^'.preg_quote($login, '#').'/('.self::GUID.')/v2\.0$#D', $issuer, $found) === 1 ? $found[1] : null;
    }

    /** Could this be the name of the issuer, before there is a token to compare it with? */
    public static function mayBe(string $login, string $described, string $issuer): bool
    {
        return str_contains($described, '{tenantid}') ? self::tenantOf($login, $issuer) !== null : $issuer === $described;
    }

    /**
     * The one issuer a token has to name: the described one, with the tenant the token itself names in its place. That is no circle: the
     * signature is checked afterwards over both, with keys that may sign for that tenant.
     *
     * @param  array<string, mixed>  $claims  not checked yet
     */
    public static function expected(string $login, string $tenant, string $described, array $claims): string
    {
        $said = is_string($claims['tid'] ?? null) ? $claims['tid'] : '';
        $wrong = new Problem('token_issuer', ['said' => Problem::said($claims['iss'] ?? '') ?: '?', 'wanted' => $described]);
        if (preg_match('/^'.self::GUID.'$/D', $said) !== 1 || ($tenant === 'organizations' && $said === self::PERSONAL)) {
            throw $wrong;
        }
        $issuer = str_replace('{tenantid}', $said, $described);

        return $issuer === self::issuer($login, $said) ? $issuer : throw $wrong;
    }

    /**
     * Every published key says for whom it signs. The one for personal accounts must not vouch for an organisation, nor the other way round.
     *
     * @param  list<mixed>  $keys
     * @return list<mixed>
     */
    public static function keysFor(array $keys, string $issuer, string $tenant): array
    {
        return array_values(array_filter($keys, fn (mixed $key): bool => is_array($key) && is_string($key['issuer'] ?? null) && str_replace('{tenantid}', $tenant, $key['issuer']) === $issuer));
    }

    /**
     * Tenant and person. "sub" is another one for every application, so a new application at Microsoft would lock everybody out; "oid" stays
     * the same and is never given out again.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function person(array $claims): string
    {
        $person = is_string($claims['oid'] ?? null) ? strtolower($claims['oid']) : '';

        return preg_match('/^'.self::GUID.'$/D', $person) === 1 ? $claims['tid'].'/'.$person : throw new Problem('no_id', ['field' => 'oid']);
    }

    /** Somebody may have entered Microsoft as an OpenID Connect provider of their own. Its addresses are worth no more there. */
    public static function speaksFor(string $issuer): bool
    {
        return in_array(strtolower((string) parse_url($issuer, PHP_URL_HOST)), ['login.microsoftonline.com', 'login.microsoftonline.us', 'login.partner.microsoftonline.cn', 'sts.windows.net', 'login.windows.net', 'login.live.com'], true);
    }
}
