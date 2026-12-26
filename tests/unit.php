<?php

// What calculates and reads: ID tokens, addresses, paths, names. Run inside a panel that has the extension:
//   docker cp tests/unit.php signin-tests-panel-1:/tmp/ && docker exec signin-tests-panel-1 php /tmp/unit.php

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\RSA;
use Signin\Attempts;
use Signin\Cbor;
use Signin\Client;
use Signin\GuestController;
use Signin\IdToken;
use Signin\Microsoft;
use Signin\Names;
use Signin\Outside;
use Signin\People;
use Signin\Problem;
use Signin\Provider;
use Signin\Steam;
use Signin\WebAuthn;

$count = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$count, &$wrong): void {
    $count++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want).', got '.json_encode($got)."\n";
    }
};
$why = function (callable $do): string {
    try {
        $do();
    } catch (Problem $problem) {
        return $problem->why;
    }

    return 'fine';
};

// ID tokens
$b64 = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
$jwk = fn ($public, array $more): array => (json_decode($public->toString('JWK'), true)['keys'][0] ?? json_decode($public->toString('JWK'), true)) + $more;
$rsa = RSA::createKey(2048);
$foreign = RSA::createKey(2048);
$small = RSA::createKey(1024);
$curves = ['ES256' => ['nistp256', 'sha256'], 'ES384' => ['nistp384', 'sha384'], 'ES512' => ['nistp521', 'sha512']];
$now = 1_800_000_000;
$claims = ['iss' => 'https://id.example', 'aud' => 'panel', 'sub' => 'ada', 'nonce' => 'n', 'iat' => $now, 'exp' => $now + 300];
$token = fn (array $head, array $body, callable $sign): string => ($text = $b64(json_encode($head)).'.'.$b64(json_encode($body))).'.'.$b64($sign($text));
$rs = fn ($key) => fn (string $text): string => $key->withHash('sha256')->withPadding(RSA::SIGNATURE_PKCS1)->sign($text);
$keys = [$jwk($rsa->getPublicKey(), ['kid' => 'one'])];
$read = fn (string $token, ?array $with = null) => $why(fn () => IdToken::read($token, $with ?? $keys, ['https://id.example'], 'panel', 'n', $now));
$signed = fn (array $change = [], array $head = ['alg' => 'RS256', 'kid' => 'one']) => $token($head, array_filter([...$claims, ...$change], fn ($value) => $value !== null), $rs($rsa));

$is('good', 'fine', $read($signed()));
foreach (['sha256' => 'PS256', 'sha384' => 'PS384', 'sha512' => 'PS512'] as $hash => $name) {
    $pss = fn (string $text): string => $rsa->withHash($hash)->withMGFHash($hash)->withSaltLength(((int) substr($hash, 3)) / 8)->withPadding(RSA::SIGNATURE_PSS)->sign($text);
    $is($name, 'fine', $read($token(['alg' => $name, 'kid' => 'one'], $claims, $pss)));
    $is("$name as RS256", 'token_signature', $read($token(['alg' => 'RS256', 'kid' => 'one'], $claims, $pss)));
}
foreach ($curves as $name => [$curve, $hash]) {
    $key = EC::createKey($curve);
    $body = $token(['alg' => $name], $claims, fn (string $text): string => $key->withHash($hash)->withSignatureFormat('IEEE')->sign($text));
    $is($name, 'fine', $read($body, [$jwk($key->getPublicKey(), [])]));
    $is("$name other key", 'token_signature', $read($body, [$jwk(EC::createKey($curve)->getPublicKey(), [])]));
}
$ed = EC::createKey('Ed25519');
$is('EdDSA', 'fine', $read($token(['alg' => 'EdDSA'], $claims, fn (string $text): string => $ed->sign($text)), [$jwk($ed->getPublicKey(), [])]));

foreach (['iss' => ['https://evil.example', 'token_issuer'], 'aud' => ['other', 'token_audience'], 'nonce' => ['x', 'token_nonce'], 'exp' => [$now - 300, 'token_time'], 'iat' => [$now + 900, 'token_time'], 'nbf' => [$now + 900, 'token_time'], 'azp' => ['other', 'token_audience'], 'sub' => ['', 'no_id']] as $name => [$value, $want]) {
    $is("wrong $name", $want, $read($signed([$name => $value])));
}
foreach (['iss' => 'token_issuer', 'aud' => 'token_audience', 'nonce' => 'token_nonce', 'exp' => 'token_time', 'iat' => 'token_time', 'sub' => 'no_id'] as $name => $want) {
    $is("no $name", $want, $read($signed([$name => null])));
}
$is('number as sub', 'no_id', $read($signed(['sub' => 5])));
$is('list as iss', 'token_issuer', $read($signed(['iss' => ['https://id.example']])));
$is('list as nonce', 'token_nonce', $read($signed(['nonce' => ['n']])));
$is('two audiences, no party', 'token_audience', $read($signed(['aud' => ['panel', 'x']])));
$is('two audiences, us as party', 'fine', $read($signed(['aud' => ['panel', 'x'], 'azp' => 'panel'])));
$is('old issue', 'token_time', $read($signed(['iat' => $now - 7200])));
$is('foreign key', 'token_signature', $read($token(['alg' => 'RS256', 'kid' => 'one'], $claims, $rs($foreign))));
$is('unknown kid', 'token_key', $read($signed([], ['alg' => 'RS256', 'kid' => 'two'])));
$is('no kid', 'fine', $read($signed([], ['alg' => 'RS256'])));
$is('small key', 'token_signature', $read($token(['alg' => 'RS256'], $claims, $rs($small)), [$jwk($small->getPublicKey(), [])]));
$is('key for encryption', 'token_key', $read($signed(), [['use' => 'enc'] + $keys[0]]));
$is('key for another algorithm', 'token_key', $read($signed(), [['alg' => 'RS512'] + $keys[0]]));
$is('crit', 'token_shape', $read($signed([], ['alg' => 'RS256', 'crit' => ['x']])));
foreach (['none', 'None', 'HS256', 'HS512', '', 'RS1', 7, null, ['RS256']] as $name) {
    $is('algorithm '.json_encode($name), 'token_algorithm', $read($signed([], ['alg' => $name])));
}
$hmac = fn (string $key) => fn (string $text): string => hash_hmac('sha256', $text, $key, true);
$is('public key as secret', 'token_algorithm', $read($token(['alg' => 'HS256', 'kid' => 'one'], $claims, $hmac($rsa->getPublicKey()->toString('PKCS8')))));
[$head, $body, $signature] = explode('.', $signed());
$is('changed claims', 'token_signature', $read($head.'.'.$b64(json_encode(['sub' => 'admin'] + $claims)).'.'.$signature));
$is('no keys', 'token_key', $read($signed(), []));
$is('nonsense keys', 'token_key', $read($signed(), ['x', null, ['kty' => 'RSA'], ['kty' => 'RSA', 'n' => [], 'e' => 1]]));
$is('unreadable key', 'token_signature', $read($signed([], ['alg' => 'RS256']), [['kty' => 'RSA', 'n' => '!!', 'e' => 'AQAB']]));
foreach (['', 'a', 'a.b', 'a.b.c', '..', "$head.$body", "$head.$body.", "$head.$body.$signature.x", "$head.$body.$signature=", " $head.$body.$signature", str_repeat('a', 70000)] as $broken) {
    $is('shape '.substr($broken, 0, 12), 'token_shape', $read($broken));
}
$is('usable keys', 1, IdToken::usable([...$keys, ['kty' => 'oct', 'k' => 'AA'], 'x']));

// Addresses
foreach (['https://id.example', 'https://id.example:8443/a?b=c', 'https://[2001:4860::8888]/'] as $url) {
    $is($url, 'fine', $why(fn () => Outside::check($url)));
}
foreach (['', 'id.example', 'http://id.example', 'ftp://id.example', 'javascript:alert(1)', 'https://', 'https:///a', 'https://a@b.example', 'https://a:b@c.example', 'https://a.example/#x', "https://a.example/\n", 'https://a.example/ b', 'https://a.example\\@b', 'https://a.example/"', 'http://127.0.0.1', 'http://localhost:1', 'file:///etc/passwd', '//a.example', 'https://a.example/'.str_repeat('a', 500)] as $url) {
    $is("address $url", 'address_shape', $why(fn () => Outside::check($url)));
}
foreach (['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111'] as $address) {
    $is($address, true, Outside::isPublic($address));
}
foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '192.0.2.1', '198.18.0.1', '::1', '::', 'fe80::1', 'fc00::1', 'fd12::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '64:ff9b::808:808', '64:ff9b:1::1', '::8.8.8.8', '::808:808', 'fec0::1', 'feff::1', '2002:7f00:1::', '::127.0.0.1', 'nonsense', ''] as $address) {
    $is("inside $address", false, Outside::isPublic($address));
}
foreach (['https://127.0.0.1/' => 'address_private', 'https://[::1]/' => 'address_private', 'https://169.254.169.254/latest' => 'address_private', 'https://localhost/' => 'address_private|address_unknown', 'https://2130706433/' => 'address_shape', 'https://database/' => 'address_private|address_unknown', 'https://no-such-name.invalid/' => 'address_unknown'] as $url => $want) {
    $is("to $url", true, in_array($why(fn () => Outside::to($url)), explode('|', $want), true));
}
// Names cURL would write differently before it connects: the checked address would then not be the one it uses.
foreach (['a%2eexample.com', '%61.example.com', '%6cocalhost', 'ex%C3%A4mple.com', 'exämple.com', "a\u{3002}example.com", "\u{ff41}.example.com", 'example.com.', 'localhost.', 'a..example.com', '.example.com', 'example.com..', '..', '.',
    '0x7f.1', '0x7f000001', '127.1', '2130706433', '0177.0.0.1', '127.0.0.01', '1.2.3.4.5', 'a.0x7f', '-a.example.com', 'a-.example.com', str_repeat('a', 64).'.example.com', 'a,b.example.com', 'a*.example.com', '[127.0.0.1', '[fe80::1%25eth0]', '[a.example.com]', '[1.1.1.1]', '[a.example.com]:1x', 'x2606:4700:4700::1111y'] as $host) {
    $is("host $host", ['address_shape', 'address_shape', 'address_shape'], [$why(fn () => Outside::check("https://$host/")), $why(fn () => Outside::meet("https://$host/")), $why(fn () => Outside::to("https://$host/"))]);
}
foreach (['example.com', 'EXAMPLE.com', 'xn--exmple-cua.com', 'a_b.example.com', '3com.example', '1.1.1.1', '[2606:4700:4700::1111]', 'a.b.c.example.com:8443'] as $host) {
    $is("host $host", 'fine', $why(fn () => Outside::check("https://$host/")));
}
$options = function (string $url): array {
    $request = Outside::to($url);

    return (fn (): array => $this->options)->call($request);
};
$is('upper case is bound in small letters', ['one.one.one.one:443:'], array_map(fn (string $line): string => implode(':', array_slice(explode(':', $line), 0, 2)).':', $options('https://ONE.one.ONE.one/')['curl'][CURLOPT_RESOLVE] ?? []));
$is('another address in the call', 'address_shape', $why(fn () => Outside::to('https://1.1.1.1/')->get('https://1.0.0.1/')));
$is('another port in the call', 'address_shape', $why(fn () => Outside::to('https://1.1.1.1/')->get('https://1.1.1.1:8443/')));
// The second line, really connected: to the stand-in, while another address was checked.
$there = gethostbyname('provider');
if ($there !== 'provider') {
    $ask = fn (array $bound): string => $why(fn () => Illuminate\Support\Facades\Http::withOptions($bound)->timeout(5)->get('http://provider:8080/control'));
    $is('connected to the checked address', 'fine', $ask(Outside::boundTo($there)));
    $is('connected elsewhere', 'address_private', $ask(Outside::boundTo('203.0.113.7')));
    $is('connected elsewhere, on a PHP that hears it late', 'address_private', $ask(['curl' => []] + Outside::boundTo('203.0.113.7')));
    $is('nothing was sent', true, (function () use ($there): bool {
        // A listener of our own: it must see a connection without a single byte.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        try {
            Illuminate\Support\Facades\Http::withOptions(Outside::boundTo('203.0.113.7'))->timeout(3)->get("http://127.0.0.1:$port/secret");
        } catch (Throwable) {
        }
        $line = @stream_socket_accept($server, 1);

        return ! defined('CURLOPT_PREREQFUNCTION') || ($line !== false && stream_get_contents($line) === '');
    })());
} else {
    echo "The stand-in is not here, so the second line was not tried.\n";
}
$before = getenv('SIGNIN_PRIVATE_ORIGINS');
foreach (['http://provider:8080' => ['http://provider:8080'], 'http://a:1, https://b' => ['http://a:1', 'https://b'], 'http://a:1/' => [], 'a, *, http://' => [], '' => []] as $set => $want) {
    putenv("SIGNIN_PRIVATE_ORIGINS=$set");
    $is("switch $set", $want, Outside::privateOrigins());
}
putenv('SIGNIN_PRIVATE_ORIGINS=http://provider:8080');
$is('allowed', 'fine', $why(fn () => Outside::to('http://provider:8080/a')));
foreach (['http://provider:8081/', 'https://provider:8080/', 'http://provider/', 'http://provider:8080@evil.example/', 'http://provider:8080.evil.example/'] as $url) {
    $is("only that one: $url", false, $why(fn () => Outside::to($url)) === 'fine');
}
putenv($before === false ? 'SIGNIN_PRIVATE_ORIGINS' : "SIGNIN_PRIVATE_ORIGINS=$before");

// Where people go afterwards
foreach (['/', '/server/ab12', '/server/ab12/files?path=/x', '/account', '/authors'] as $path) {
    $is("path $path", $path, Attempts::path($path));
}
foreach (['', null, [], 5, 'https://evil.example', '//evil.example', '/\\evil.example', '\\\\evil', "/\tx", "/a\nb", 'javascript:alert(1)', '/auth/login', '/AUTH/logout', '/extensions/signin/back/x', 'server', '/a\\b', '/'.str_repeat('a', 2000)] as $path) {
    $is('path '.json_encode($path), '/', Attempts::path($path));
}
$is('challenge (RFC 7636)', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Attempts::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
$is('random', 43, strlen(Attempts::random()));

// Names
foreach (['Ada' => 'ada', 'Ada Example' => 'ada-example', 'Jörg' => 'jorg', '__xyz__' => 'xyz', 'a..b' => 'a..b', str_repeat('a', 80) => str_repeat('a', 40)] as $wish => $want) {
    $is("name $wish", $want, Names::clean((string) $wish));
}
foreach (['', '   ', '🎮', '<>', '..'] as $wish) {
    $is("name $wish", 1, preg_match('/^user-[a-z0-9]{8}$/', Names::clean($wish)));
}
$is('taken', 'ada-3', Names::free('Ada', fn (string $name): bool => in_array($name, ['ada', 'ada-2'], true)));
$is('all taken', 1, preg_match('/^ada-[a-z0-9]{8}$/', Names::free('Ada', fn (string $name): bool => true)));
$is('two names', ['Ada', 'Example Lovelace'], Names::person('Ada Example Lovelace', 'ada'));
$is('one name', ['Ada', 'ada'], Names::person('Ada', 'ada'));
$is('no name', ['ada', 'ada'], Names::person(' ', 'ada'));

// Names nobody gets by themself, and ordinary ones that only look a little like them
foreach (['root', 'Admin', 'ADMIN', 'adm1n', 'admin7', 'the admin', 'admin_2', 'John Support', 'moderator', 'Administrateur', 'Modérateur', 'soporte', 'المشرف', 'администратор', '管理员'] as $name) {
    $is("reserved $name", 1, preg_match('/^user-[a-z0-9]+$/', Names::clean($name)));
}
foreach (['ada' => 'Ada', 'admiral' => 'admiral', 'rooted' => 'rooted', 'teamwork' => 'teamwork', 'modest' => 'modest', 'mira-vogel' => 'Mira Vogel', 'systematic' => 'systematic'] as $want => $name) {
    $is("free to take $name", $want, Names::clean($name));
}

// Another extension may name people with rights over others
$person = (new Pterodactyl\Models\User)->forceFill(['id' => 0, 'root_admin' => false]);
$is('ordinary person', false, People::isPowerful($person));
Illuminate\Support\Facades\Event::listen('signin.powerful', fn ($user) => $user->id === 0 ? true : null);
$is('named by another extension', true, People::isPowerful($person));
$is('not everybody then', false, People::isPowerful((new Pterodactyl\Models\User)->forceFill(['id' => -1, 'root_admin' => false])));

// One number at two providers is two people
$one = new Provider(['kind' => 'oidc', 'addresses' => ['issuer' => 'https://a.example'], 'fields' => [], 'rules' => []]);
$two = new Provider(['kind' => 'oidc', 'addresses' => ['issuer' => 'https://b.example'], 'fields' => [], 'rules' => []]);
$is('basis', false, $one->subject('1') === $two->subject('1'));
$is('secret stays away', false, array_key_exists('client_secret', (new Provider(['client_secret' => 'x']))->toArray()));

// The redirect address: shown, sent and answered are one and the same, whatever APP_URL looks like
$usual = config('app.url');
foreach ([
    'https://panel.example.com' => 'https://panel.example.com', 'https://panel.example.com/' => 'https://panel.example.com', 'https://panel.example.com///' => 'https://panel.example.com',
    'https://www.panel.example.com' => 'https://www.panel.example.com', 'https://panel.example.com:8443' => 'https://panel.example.com:8443', 'https://panel.example.com:8443/' => 'https://panel.example.com:8443',
    'http://localhost' => 'http://localhost', 'http://192.0.2.7:8080' => 'http://192.0.2.7:8080', 'https://example.com/panel' => 'https://example.com/panel',
] as $set => $start) {
    config(['app.url' => $set]);
    foreach (['github', 'zrzur'] as $kind) {
        $one = new Provider(['kind' => $kind, 'slug' => "$kind-2", 'client_id' => 'x', 'addresses' => [], 'fields' => [], 'rules' => []]);
        $shown = Provider::redirect($one->slug);
        $is("redirect of $set", "$start/extensions/signin/back/$kind-2", $shown);
        parse_str((string) parse_url((new Client($one))->signInAddress(['state' => 's', 'verifier' => 'v', 'nonce' => 'n']), PHP_URL_QUERY), $sent);
        $is("sent of $set to $kind", $shown, $sent['redirect_uri'] ?? null);
        if (! str_ends_with($start, '/panel')) {
            $route = app('router')->getRoutes()->match(Illuminate\Http\Request::create($shown));
            $is("answered at $set", [GuestController::class.'@back', "$kind-2"], [$route->getActionName(), $route->parameter('slug')]);
        }
    }
}
config(['app.url' => $usual]);

// What Google packs into the address of its page for mistakes. The first is a real answer to a made up client.
$google = (new ReflectionMethod(Client::class, 'googleSays'))->invoke(...);
$packed = fn (string $code, string $text): string => 'https://accounts.google.com/signin/oauth/error?authError='.rtrim(strtr(base64_encode("\n".chr(strlen($code)).$code."\x12".(strlen($text) > 127 ? chr(strlen($text) % 128 + 128).chr(intdiv(strlen($text), 128)) : chr(strlen($text))).$text."\x20\x90\x03"), '+/', '-_'), '=').'&flowName=GeneralOAuthFlow';
$is('google, unknown client', ['invalid_client', 'The OAuth client was not found.'], array_map(trim(...), $google(null, 'https://accounts.google.com/signin/oauth/error?authError=Cg5pbnZhbGlkX2NsaWVudBIfVGhlIE9BdXRoIGNsaWVudCB3YXMgbm90IGZvdW5kLiCRAw&flowName=GeneralOAuthFlow')));
$is('google, redirect', 'redirect_uri_mismatch', $google(null, $packed('redirect_uri_mismatch', str_repeat('You cannot sign in to this app. ', 7)))[0]);
$is('google, sign-in page', [null, ''], $google(null, 'https://accounts.google.com/v3/signin/identifier?client_id=x'));
$is('google, nonsense', [null, ''], $google(null, 'https://accounts.google.com/signin/oauth/error?authError[]=x'));

// The words: every one that PHP can say, in every language
$said = [];
foreach (glob('/app/extensions/signin/php/*.php') as $file) {
    preg_match_all("/new Problem\\((?:[^'()]*\\? )?'([a-z_]+)'(?: : '([a-z_]+)')?/", (string) file_get_contents($file), $all);
    $said = [...$said, ...$all[1], ...array_filter($all[2])];
}
foreach (array_unique($said) as $word) {
    foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'] as $language) {
        $is("word $word in $language", true, trans()->has("ext-signin::ui.problem.$word", $language, false) || trans()->has("ext-signin::ui.check.$word", $language, false));
    }
}

// A line end behind a path is not part of it
$is('path with a line end', '/', Attempts::path("/account\n"));
// cURL cannot read an address in its list of names, and needs none there. Nobody is asked here.
foreach (['https://[2606:4700:4700::1111]/' => false, 'https://1.1.1.1/' => false] as $url => $want) {
    $is("no name to hold for $url", $want, isset(Outside::to($url)->getOptions()['curl'][CURLOPT_RESOLVE]));
}

// Microsoft: which issuer belongs to which choice of accounts
$ms = Microsoft::LOGIN;
$tenant = '11111111-2222-4333-8444-555555555555';
$personal = '9188040d-6c67-4c5b-b112-36a304b66dad';
foreach ([
    ['common', "$ms/{tenantid}/v2.0", true], ['organizations', "$ms/{tenantid}/v2.0", true], ['common', "$ms/$tenant/v2.0", false], ['consumers', "$ms/$personal/v2.0", true], ['consumers', "$ms/{tenantid}/v2.0", false],
    ['consumers', "$ms/$tenant/v2.0", false], [$tenant, "$ms/$tenant/v2.0", true], [$tenant, "$ms/$personal/v2.0", false], [$tenant, "$ms/{tenantid}/v2.0", false], ['house.test', "$ms/$tenant/v2.0", true],
    ['house.test', "$ms/{tenantid}/v2.0", false], ['house.test', "https://evil.example/$tenant/v2.0", false], [$tenant, "$ms/$tenant/v1.0", false], [$tenant, "$ms/$tenant/v2.0\n", false],
] as [$who, $issuer, $want]) {
    $is("issuer $issuer for $who", $want, Microsoft::describes($ms, $who, $issuer));
}
$many = "$ms/{tenantid}/v2.0";
$is('issuer of an organisation', "$ms/$tenant/v2.0", Microsoft::expected($ms, 'common', $many, ['tid' => $tenant]));
$is('issuer of a person', "$ms/$personal/v2.0", Microsoft::expected($ms, 'common', $many, ['tid' => $personal]));
foreach (['person where only organisations may' => ['organizations', $many, $personal], 'other organisation' => [$tenant, "$ms/$tenant/v2.0", $personal], 'no number' => ['common', $many, 'x'], 'path as tenant' => ['common', $many, "$tenant/../x"],
    'line end' => ['common', $many, "$tenant\n"], 'capital letters' => ['common', $many, 'ABCDEFAB-2222-4333-8444-555555555555'], 'list' => ['common', $many, [$tenant]], 'nothing' => ['common', $many, null]] as $name => [$who, $said, $tid]) {
    $is("tenant: $name", 'token_issuer', $why(fn () => Microsoft::expected($ms, $who, $said, ['tid' => $tid])));
}
$its = [['kid' => 'work', 'issuer' => $many], ['kid' => 'home', 'issuer' => "$ms/$personal/v2.0"], ['kid' => 'nobody'], ['kid' => 'list', 'issuer' => [$many]], 'no key'];
$is('keys for an organisation', ['work'], array_column(Microsoft::keysFor($its, "$ms/$tenant/v2.0", $tenant), 'kid'));
$is('keys for a person', ['work', 'home'], array_column(Microsoft::keysFor($its, "$ms/$personal/v2.0", $personal), 'kid'));
$is('person', "$tenant/00000000-0000-4000-8000-0000000000a1", Microsoft::person(['tid' => $tenant, 'oid' => '00000000-0000-4000-8000-0000000000A1', 'sub' => 'x']));
foreach ([null, '', 'x', ['00000000-0000-4000-8000-0000000000a1'], "00000000-0000-4000-8000-0000000000a1\n"] as $oid) {
    $is('oid '.json_encode($oid), 'no_id', $why(fn () => Microsoft::person(['tid' => $tenant, 'oid' => $oid, 'sub' => 'x'])));
}
$is('Microsoft as a provider of one\'s own', [true, true, false, false], array_map(Microsoft::speaksFor(...), ["$ms/$tenant/v2.0", 'https://STS.windows.net/x/', 'https://login.microsoftonline.com.evil.example/', 'https://id.example']));
foreach (['common' => 1, 'organizations' => 1, 'consumers' => 1, $tenant => 1, 'house.onmicrosoft.com' => 1, 'common/../x' => 0, 'x' => 0, '..' => 0, 'a.b/c' => 0, "house.test\n" => 0, 'https://house.test' => 0, '' => 0] as $who => $want) {
    $is("tenant $who", $want, preg_match(Microsoft::TENANT, (string) $who));
}
$is('peek reads what is there', 'https://id.example', IdToken::peek($signed())['iss']);
$is('peek at nonsense', ['token_shape', 'token_shape', 'token_shape'], array_map(fn (string $text): string => $why(fn () => IdToken::peek($text)), ['', 'a.b', 'a.%%.c']));

// Steam
$back = Provider::redirect('steam');
$id = Steam::HOME.'/openid/id/76561197960287930';
$when = strtotime('2026-12-26T06:00:00Z');
$fields = ['ns' => 'http://specs.openid.net/auth/2.0', 'mode' => 'id_res', 'op_endpoint' => Steam::HOME.'/openid/login', 'claimed_id' => $id, 'identity' => $id, 'return_to' => "$back?state=abc",
    'response_nonce' => '2026-12-26T06:00:00Zq8xL', 'assoc_handle' => '1', 'signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle', 'sig' => 'x'];
$steam = fn (array $change = [], int $at = 0) => $why(fn () => Steam::read(array_filter([...$fields, ...$change], fn ($value) => $value !== null), Steam::HOME, $back, 'abc', $when + $at));
$is('steam: person', '76561197960287930', Steam::read($fields, Steam::HOME, $back, 'abc', $when));
$http = str_replace('https:', 'http:', $id);
$is('steam: http as in one of its pages', 'fine', $steam(['claimed_id' => $http, 'identity' => $http]));
$is('steam: four minutes', ['fine', 'fine'], [$steam([], 240), $steam([], -240)]);
$is('steam: six minutes', ['steam_old', 'steam_old'], [$steam([], 360), $steam([], -360)]);
$is('steam: cancelled', 'denied', $steam(['mode' => 'cancel']));
$is('steam: fault', 'sent_back', $steam(['mode' => 'error', 'error' => 'x']));
foreach (['ns' => 'http://openid.net/signon/1.1', 'mode' => 'checkid_setup', 'op_endpoint' => 'https://evil.example/openid/login', 'return_to' => "$back?state=abd", 'identity' => $http, 'response_nonce' => 'yesterday', 'signed' => 'op_endpoint,identity,return_to,response_nonce,assoc_handle'] as $name => $value) {
    $is("steam: wrong $name", 'steam_field', $steam([$name => $value]));
}
foreach (['ns', 'mode', 'op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle', 'signed'] as $name) {
    $is("steam: no $name", 'steam_field', $steam([$name => null]));
}
foreach (['https://steamcommunity.com.evil.example/openid/id/76561197960287930', 'https://evil.example/openid/id/76561197960287930', 'https://steamcommunity.com/openid/id/76561197960287930/', "$id\n", "$id?x", 'https://steamcommunity.com/id/76561197960287930',
    'https://steamcommunity.com/openid/id/103582791429521412', 'https://steamcommunity.com/openid/id/7656119796028793', 'https://steamcommunity.com/openid/id/76561197960287930x', 'https://steamcommunity.com/openid/id/90000000000000000', 'https://user@steamcommunity.com/openid/id/76561197960287930'] as $claimed) {
    $is('steam: '.$claimed, 'steam_field', $steam(['claimed_id' => $claimed, 'identity' => $claimed]));
}
$is('steam: dots in names', ['ns' => 'a b', 'x.y' => '+'], Steam::fields('state=1&openid.ns=a%20b&openid.x.y=%2B&openid_ns=evil'));
$is('steam: a name twice', 'steam_field', $why(fn () => Steam::fields('openid.identity=a&openid.identity=b')));
$is('steam: a name twice, written differently', 'steam_field', $why(fn () => Steam::fields('openid.identity=a&openid%2Eidentity=b')));
$is('steam: a list', 'steam_field', $why(fn () => Steam::fields('openid.identity[]=a')));
$is('steam: line end inside', 'steam_field', $why(fn () => Steam::fields('openid.identity=a%0Ais_valid:true')));
$is('steam: too long', 'steam_field', $why(fn () => Steam::fields('openid.a='.str_repeat('x', 9000))));
$is('steam: question', ['openid.mode' => 'check_authentication', 'openid.sig' => 'x'], array_intersect_key(Steam::question($fields), ['openid.mode' => 1, 'openid.sig' => 1]));
$is('steam: everything is asked about', count($fields), count(Steam::question($fields)));
$ns = 'ns:http://specs.openid.net/auth/2.0';
foreach (["$ns\nis_valid:true\n" => true, "is_valid:true\n$ns" => true, "$ns\nis_valid:false\n" => false, "$ns\nis_valid:true\nis_valid:false\n" => false, "$ns\nis_valid: true\n" => false, "$ns\nis_valid:TRUE\n" => false, "$ns\nx:is_valid:true\n" => false, "is_valid:true\n" => false, "$ns\n" => false, '' => false, '<p>is_valid:true</p>' => false] as $text => $want) {
    $is('steam: answer '.json_encode($text), $want, Steam::confirms($text));
}
$sent = [];
parse_str((string) parse_url(Steam::signInAddress(Steam::HOME, $back, 'a b'), PHP_URL_QUERY), $sent);
$is('steam: way back', "$back?state=a%20b", $sent['openid_return_to']);

// CBOR
$cbor = function (mixed $value) use (&$cbor): string {
    $head = fn (int $kind, int $size): string => $size < 24 ? chr($kind << 5 | $size) : ($size < 256 ? chr($kind << 5 | 24).chr($size) : chr($kind << 5 | 25).pack('n', $size));

    return match (true) {
        is_bool($value) => $value ? "\xf5" : "\xf4",
        is_int($value) => $value >= 0 ? $head(0, $value) : $head(1, -1 - $value),
        is_string($value) => $head(3, strlen($value)).$value,
        $value instanceof Stringable => $head(2, strlen((string) $value)).$value,
        array_is_list($value) && $value !== [] => $head(4, count($value)).implode('', array_map($cbor, $value)),
        default => $head(5, count($value)).implode('', array_map(fn (int|string $name): string => $cbor($name).$cbor($value[$name]), array_keys($value))),
    };
};
$bytes = fn (string $raw): Stringable => Illuminate\Support\Str::of($raw);
$is('cbor', ['fmt' => 'none', 'n' => [1, -7, 300, true]], Cbor::whole($cbor(['fmt' => 'none', 'n' => [1, -7, 300, true]])));
$is('cbor: numbers as names', [1 => 2, -1 => 'x'], Cbor::whole($cbor([1 => 2, -1 => 'x'])));
foreach (['nothing' => '', 'cut off' => "\x45abc", 'something behind it' => "\x01\x01", 'endless' => "\x5f\x41a\xff", 'tag' => "\xc0\x01", 'fraction' => "\xf9\x3c\x00", 'name twice' => "\xa2\x01\x01\x01\x02", 'number as text' => "\xa1\x611\x01", 'list as name' => "\xa1\x80\x01",
    'huge list' => "\x9b\x7f\xff\xff\xff\xff\xff\xff\xff", 'more than PHP can count' => "\x1b\xff\xff\xff\xff\xff\xff\xff\xff", 'huge text' => "\x7a\xff\xff\xff\xffx", 'too deep' => str_repeat("\x81", 50)."\x01", 'reserved' => "\x1c"] as $name => $text) {
    $is("cbor: $name", 'passkey_failed', $why(fn () => Cbor::whole($text)));
}

// Passkeys
foreach (['https://Panel.Example.com' => ['id' => 'panel.example.com', 'origin' => 'https://panel.example.com'], 'https://panel.example.com:443/' => ['id' => 'panel.example.com', 'origin' => 'https://panel.example.com'], 'https://panel.example.com:8443/x' => ['id' => 'panel.example.com', 'origin' => 'https://panel.example.com:8443'],
    'http://localhost:8080' => ['id' => 'localhost', 'origin' => 'http://localhost:8080'], 'http://a.localhost' => ['id' => 'a.localhost', 'origin' => 'http://a.localhost'], 'http://panel.example.com' => null, 'https://192.168.1.4' => null, 'https://[::1]' => null, 'https://panel' => null, 'ftp://localhost' => null, 'panel' => null, '' => null] as $address => $want) {
    $is("passkeys at $address", $want, WebAuthn::home($address));
}
$home = ['id' => 'panel.example.com', 'origin' => 'https://panel.example.com'];
$client = fn (string $type, array $more = []): string => json_encode($more + ['type' => $type, 'challenge' => 'c1', 'origin' => $home['origin'], 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
$raw = fn (string $text): string => base64_decode(strtr($text, '-_', '+/'));
$device = fn (int $flags = 0x05, int $count = 0, string $more = '', string $at = 'panel.example.com'): string => hash('sha256', $at, true).chr($flags).pack('N', $count).$more;
$ecKey = EC::createKey('nistp256');
$pub = $jwk($ecKey->getPublicKey(), []);
$cose = [1 => 2, 3 => -7, -1 => 1, -2 => $bytes($raw($pub['x'])), -3 => $bytes($raw($pub['y']))];
$holds = fn (array $key, string $id = 'credential-1'): string => str_repeat("\0", 16).pack('n', strlen($id)).$id.$cbor($key);
$object = fn (string $said, array $more = []): string => $cbor($more + ['fmt' => 'none', 'attStmt' => [], 'authData' => $bytes($said)]);
$make = fn (string $attestation, ?string $said = null) => WebAuthn::made($home, 'c1', $said ?? $client('webauthn.create'), $attestation);
$made = $make($object($device(0x5d, 3, $holds($cose))));
$is('passkey made', ['credential-1', 3, true, true], [$made['id'], $made['count'], $made['copies'], $made['copied']]);
$ed2 = EC::createKey('Ed25519');
$edMade = $make($object($device(0x45, 0, $holds([1 => 1, 3 => -8, -1 => 6, -2 => $bytes($raw($jwk($ed2->getPublicKey(), [])['x']))]))));
$rsaPub = $keys[0];
$rsaMade = $make($object($device(0x45, 0, $holds([1 => 3, 3 => -257, -1 => $bytes($raw($rsaPub['n'])), -2 => $bytes($raw($rsaPub['e']))]))));
$is('with something added by the device', 'fine', $why(fn () => $make($object($device(0xc5, 0, $holds($cose).$cbor(['credProtect' => 2]))))));
$is('another statement about the make is not looked at', 'fine', $why(fn () => $make($object($device(0x45, 0, $holds($cose)), ['fmt' => 'packed', 'attStmt' => ['alg' => -7, 'sig' => $bytes('x')]]))));
$smallPub = $jwk($small->getPublicKey(), []);
foreach ([
    'nobody there' => $device(0x44, 0, $holds($cose)), 'not shown who' => $device(0x41, 0, $holds($cose)), 'copied but must not be' => $device(0x55, 0, $holds($cose)), 'another panel' => $device(0x45, 0, $holds($cose), 'evil.example'),
    'no key' => $device(0x05), 'says there is one' => $device(0x45), 'cut off' => substr($device(0x45, 0, $holds($cose)), 0, -5), 'something behind it' => $device(0x45, 0, $holds($cose).'x'), 'says more follows' => $device(0xc5, 0, $holds($cose)),
    'no number' => $device(0x45, 0, $holds($cose, '')), 'endless number' => $device(0x45, 0, $holds($cose, str_repeat('x', 1024))),
    'not on the curve' => $device(0x45, 0, $holds([-3 => $bytes(str_repeat("\x01", 32))] + $cose)), 'point at nothing' => $device(0x45, 0, $holds([-2 => $bytes(str_repeat("\0", 32)), -3 => $bytes(str_repeat("\0", 32))] + $cose)),
    'short number in the key' => $device(0x45, 0, $holds([-2 => $bytes('x')] + $cose)), 'other curve' => $device(0x45, 0, $holds([-1 => 2] + $cose)), 'unknown signature' => $device(0x45, 0, $holds([3 => -47] + $cose)), 'kind and signature do not fit' => $device(0x45, 0, $holds([3 => -257] + $cose)),
    'small RSA key' => $device(0x45, 0, $holds([1 => 3, 3 => -257, -1 => $bytes($raw($smallPub['n'])), -2 => $bytes($raw($smallPub['e']))])), 'too short' => 'x', 'nothing' => '',
] as $name => $said) {
    $is("new passkey: $name", 'passkey_failed', $why(fn () => $make($object($said))));
}
foreach (['other question' => ['challenge' => 'c2'], 'no question' => ['challenge' => null], 'list as question' => ['challenge' => ['c1']], 'other page' => ['origin' => 'https://evil.example'], 'other port' => ['origin' => 'https://panel.example.com:8443'], 'without https' => ['origin' => 'http://panel.example.com'], 'inside another page' => ['crossOrigin' => true],
    'under another page' => ['topOrigin' => 'https://evil.example'], 'signing in instead' => ['type' => 'webauthn.get']] as $name => $more) {
    $is("new passkey: $name", 'passkey_failed', $why(fn () => $make($object($device(0x45, 0, $holds($cose))), $client('webauthn.create', $more))));
}
$is('new passkey: no JSON', 'passkey_failed', $why(fn () => $make($object($device(0x45, 0, $holds($cose))), 'x')));
$is('new passkey: nothing at all', 'passkey_failed', $why(fn () => $make('')));
$use = fn (string $said, string $told, callable $sign, string $key, bool $copies = false, ?string $signedOver = null) => $why(fn () => WebAuthn::used($home, 'c1', $told, $said, $sign($signedOver ?? $said.hash('sha256', $told, true)), $key, $copies));
$es = fn (string $text): string => $ecKey->withHash('sha256')->withSignatureFormat('ASN1')->sign($text);
$get = $client('webauthn.get');
$is('ES256', 'fine', $use($device(0x1d, 4), $get, $es, $made['key'], true));
$is('EdDSA passkey', 'fine', $use($device(), $get, fn (string $text): string => $ed2->sign($text), $edMade['key']));
$is('RS256 passkey', 'fine', $use($device(), $get, $rs($rsa), $rsaMade['key']));
$is('key of somebody else', 'passkey_failed', $use($device(), $get, fn (string $text): string => EC::createKey('nistp256')->withHash('sha256')->sign($text), $made['key']));
$is('RSA key of somebody else', 'passkey_failed', $use($device(), $get, $rs($foreign), $rsaMade['key']));
$is('signature in another form', 'passkey_failed', $use($device(), $get, fn (string $text): string => $ecKey->withHash('sha256')->withSignatureFormat('IEEE')->sign($text), $made['key']));
$is('no signature', ['passkey_failed', 'passkey_failed', 'passkey_failed'], array_map(fn (string $key): string => $use($device(), $get, fn (): string => '', $key), [$made['key'], $edMade['key'], $rsaMade['key']]));
$is('signature of noughts', 'passkey_failed', $use($device(), $get, fn (): string => "\x30\x06\x02\x01\x00\x02\x01\x00", $made['key']));
$is('signed something else', 'passkey_failed', $use($device(), $get, $es, $made['key'], false, 'x'));
$is('suddenly may be copied', 'passkey_failed', $use($device(0x0d), $get, $es, $made['key'], false));
$is('suddenly may not be copied', 'passkey_failed', $use($device(), $get, $es, $made['key'], true));
$is('nobody shown', 'passkey_failed', $use($device(0x01), $get, $es, $made['key']));
$is('made for another panel', 'passkey_failed', $use($device(0x05, 0, '', 'evil.example'), $get, $es, $made['key']));
foreach (['challenge' => 'c2', 'origin' => 'https://evil.example', 'type' => 'webauthn.create', 'crossOrigin' => true, 'topOrigin' => 'https://evil.example'] as $name => $value) {
    $is("sign-in with another $name", 'passkey_failed', $use($device(), $client('webauthn.get', [$name => $value]), $es, $made['key']));
}

echo $wrong === 0 ? "All $count right.\n" : "$wrong of $count wrong.\n";
exit($wrong === 0 ? 0 : 1);
