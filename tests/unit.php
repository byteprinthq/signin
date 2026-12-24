<?php

// What calculates and reads: ID tokens, addresses, paths, names. Run inside a panel that has the extension:
//   docker cp tests/unit.php signin-tests-panel-1:/tmp/ && docker exec signin-tests-panel-1 php /tmp/unit.php

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\RSA;
use Signin\Attempts;
use Signin\Client;
use Signin\GuestController;
use Signin\IdToken;
use Signin\Names;
use Signin\Outside;
use Signin\People;
use Signin\Problem;
use Signin\Provider;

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
foreach (['https://127.0.0.1/' => 'address_private', 'https://[::1]/' => 'address_private', 'https://169.254.169.254/latest' => 'address_private', 'https://localhost/' => 'address_private|address_unknown', 'https://2130706433/' => 'address_private|address_unknown', 'https://database/' => 'address_private|address_unknown', 'https://no-such-name.invalid/' => 'address_unknown'] as $url => $want) {
    $is("to $url", true, in_array($why(fn () => Outside::to($url)), explode('|', $want), true));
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

echo $wrong === 0 ? "All $count right.\n" : "$wrong of $count wrong.\n";
exit($wrong === 0 ? 0 : 1);
