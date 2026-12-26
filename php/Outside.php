<?php

declare(strict_types=1);

namespace Signin;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    private const int MAX_BYTES = 524288;

    /** A request to this address only: checked, bound to the address that was checked, without being sent on. */
    public static function to(string $url, int $seconds = 10): PendingRequest
    {
        self::check($url);
        $parts = parse_url($url);
        $host = self::host($url);
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        $bound = [];
        if (! self::isAllowedPrivate($url)) {
            $address = self::address($host);
            $bound = self::boundTo($address);
            // The name is not looked up a second time, so it cannot change its mind in between. An address is not looked up at all, and cURL cannot read one here.
            filter_var($host, FILTER_VALIDATE_IP) === false && $bound['curl'][CURLOPT_RESOLVE] = ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)];
        }
        $size = 0;
        $body = Utils::streamFor(Utils::tryFopen('php://temp', 'r+'));

        return Http::withHeaders(['User-Agent' => 'Byteprint-Signin/1.0', 'Accept' => 'application/json'])
            ->timeout($seconds)
            ->connectTimeout(5)
            // What was checked is what is asked, whatever stands in the call that follows.
            ->withRequestMiddleware(function (RequestInterface $request) use ($parts, $host, $port): RequestInterface {
                $asked = $request->getUri();

                return [$asked->getScheme(), trim($asked->getHost(), '[]'), $asked->getPort() ?? ($asked->getScheme() === 'https' ? 443 : 80)] === [$parts['scheme'], $host, $port]
                    ? $request : throw new Problem('address_shape', ['address' => Problem::said((string) $asked, 200)]);
            })
            ->withOptions($bound + [
                'allow_redirects' => false,
                'proxy' => '',
                // An answer that does not end is cut off.
                'sink' => FnStream::decorate($body, ['write' => function (string $part) use ($body, &$size): int {
                    $size += strlen($part);

                    return $size > self::MAX_BYTES ? 0 : $body->write($part);
                }]),
            ]);
    }

    /**
     * The second line behind CURLOPT_RESOLVE: cURL also says where it really is. Where PHP can hear that before anything is sent (8.4), nothing
     * leaves; elsewhere nothing of the answer is used.
     *
     * @return array<string, mixed>
     */
    public static function boundTo(string $address): array
    {
        $same = fn (string $there): bool => $there !== '' && @inet_pton($there) === inet_pton($address);

        return [
            'curl' => defined('CURLOPT_PREREQFUNCTION')
                ? [constant('CURLOPT_PREREQFUNCTION') => fn (mixed $curl, string $there): int => constant($same($there) ? 'CURL_PREREQFUNC_OK' : 'CURL_PREREQFUNC_ABORT')] : [],
            'on_stats' => function (TransferStats $stats) use ($same, $address): void {
                $there = (string) $stats->getHandlerStat('primary_ip');
                // Without an answer and without an address there was no connection at all; cURL says why.
                if (($stats->hasResponse() || $there !== '') && ! $same($there)) {
                    throw new Problem('address_private', ['host' => $there ?: $address]);
                }
            },
        ];
    }

    /** Is this an address we would open or send a browser to? Looks at the text only. */
    public static function check(string $url): void
    {
        $parts = parse_url($url);
        $whole = is_array($parts) && ($parts['host'] ?? '') !== '' && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && preg_match('/[\s\x00-\x1f\x7f\\\\<>"]/', $url) !== 1 && strlen($url) <= 500 && self::isPlain(self::host($url));
        if (! $whole || (($parts['scheme'] ?? '') !== 'https' && ! self::isAllowedPrivate($url))) {
            throw new Problem('address_shape', ['address' => Problem::said($url, 200)]);
        }
    }

    private static function host(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        // Brackets belong to IPv6 and to nothing else.
        return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? substr($host, 1, -1) : $host;
    }

    /**
     * Only names that cURL takes letter for letter. It rewrites others before it connects ("%2e", letters outside ASCII, 0x7f.1, a dot at the
     * end), and then looks up another name than the one that was checked. Names with such letters have to be written as xn--.
     */
    private static function isPlain(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return strlen($host) <= 253 && preg_match('/^([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?\.)*(?!(0x[0-9a-f]*|[0-9]+)$)[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?$/D', $host) === 1;
    }

    /** The same, and nobody private lives there. For what is typed into a form, so that it is said at once. */
    public static function meet(string $url): void
    {
        self::check($url);
        if (! self::isAllowedPrivate($url)) {
            self::address(self::host($url));
        }
    }

    /**
     * Addresses inside the owner's network that may be used all the same, for a provider at home and for tests. They come from
     * the environment of the panel only (SIGNIN_PRIVATE_ORIGINS, separated by commas), never from a form.
     *
     * @return list<string>
     */
    public static function privateOrigins(): array
    {
        $origins = preg_split('/[\s,]+/', strtolower((string) getenv('SIGNIN_PRIVATE_ORIGINS')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($origins, fn (string $origin): bool => self::origin($origin) === $origin));
    }

    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ! isset($parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function isAllowedPrivate(string $url): bool
    {
        return in_array(self::origin($url), self::privateOrigins(), true);
    }

    private static function address(string $host): string
    {
        // Names that only mean something at home, whatever the panel's name server says about them.
        if (filter_var($host, FILTER_VALIDATE_IP) === false && preg_match('/^[^.]+$|(^|\.)(localhost|local|internal|lan|home\.arpa)$/', rtrim($host, '.')) === 1) {
            throw new Problem('address_private', ['host' => $host]);
        }
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        foreach ($all as $address) {
            if (! self::isPublic($address)) {
                throw new Problem('address_private', ['host' => $host]);
            }
        }

        return $all[0] ?? throw new Problem('address_unknown', ['host' => $host]);
    }

    public static function isPublic(string $address): bool
    {
        $raw = @inet_pton($address);
        // ::/96, NAT64 (64:ff9b::/32, which also holds the private range 64:ff9b:1::/48) and the old site addresses fec0::/10 lead inside.
        if ($raw !== false && strlen($raw) === 16 && (str_starts_with($raw, str_repeat("\0", 12)) || str_starts_with($raw, "\x00\x64\xff\x9b") || (ord($raw[0]) === 0xFE && ord($raw[1]) >= 0xC0))) {
            return false;
        }
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff") => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // Addresses for many at once (224.0.0.0/4 and ff00::/8) belong to no server.
        if ($raw === false || (strlen($raw) === 4 ? ord($raw[0]) >= 224 : $raw[0] === "\xff")) {
            return false;
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
