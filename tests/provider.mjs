// A pretended provider for tests: OpenID Connect at /, a Zrzur-like one at /zrzur, a plain OAuth 2 one at /plain, and behind /ms, /gitlab,
// /twitch and /steam ones that answer as the documentation of Microsoft, GitLab, Twitch and Steam says (the pages are named in php/).
// It checks what a real one checks (exact redirect address, PKCE, one use per code, client secret) and can be told to lie.
// The issuer is the name the panel knows it by (INSIDE); the browser goes to PUBLIC. See compose.yml.
import { createServer } from 'node:http';
import { createHash, createHmac, generateKeyPairSync, randomBytes, sign, timingSafeEqual } from 'node:crypto';

// With PEOPLE (used by look.sh) it asks people in a browser who they are, instead of sending everybody straight back.
const { PORT = '8080', PUBLIC, INSIDE, REDIRECT, PEOPLE } = process.env;
const crowd = PEOPLE ? JSON.parse(PEOPLE) : [];
const client = { id: 'panel', secret: 'only-for-tests' };
const rsa = generateKeyPairSync('rsa', { modulusLength: 2048 });
const other = generateKeyPairSync('rsa', { modulusLength: 2048 });
const ec = generateKeyPairSync('ec', { namedCurve: 'P-256' });
const ed = generateKeyPairSync('ed25519');
const jwk = (pair, more) => ({ ...pair.publicKey.export({ format: 'jwk' }), use: 'sig', ...more });
const codes = new Map();
const tokens = new Map();
let person;
let lie;
let ours;
let seen;
const reset = () => {
    person = { sub: 'ada-1', name: 'Ada Example', username: 'ada', email: 'ada@example.test', verified: true, servers: [] };
    lie = '';
    ours = REDIRECT;
    seen = { revoked: 0, authorize: null, token: null };
};
reset();

const b64 = (data) => Buffer.from(typeof data === 'string' ? data : JSON.stringify(data)).toString('base64url');
const random = () => randomBytes(24).toString('base64url');

function idToken({ who, nonce, scope = '', name = INSIDE, exact = false }) {
    const now = Math.floor(Date.now() / 1000);
    const claims = { iss: lie === 'issuer' ? 'https://evil.example' : name, aud: client.id, sub: who.sub, nonce, iat: now, exp: now + 300, name: who.name, preferred_username: who.username };
    // GitLab gives the address only to whoever asked for it.
    if (lie !== 'email-elsewhere' && (!exact || scope.split(' ').includes('email'))) Object.assign(claims, { email: who.email, email_verified: who.verified });
    if (lie === 'audience') claims.aud = 'somebody-else';
    if (lie === 'party') Object.assign(claims, { aud: [client.id, 'somebody-else'], azp: 'somebody-else' });
    if (lie === 'old') Object.assign(claims, { iat: now - 900, exp: now - 600 });
    if (lie === 'future') Object.assign(claims, { iat: now + 900, exp: now + 1200 });
    if (lie === 'nonce') claims.nonce = 'another';
    if (lie === 'no-nonce') delete claims.nonce;
    if (lie === 'no-sub') delete claims.sub;
    const head = { alg: 'RS256', kid: 'one', typ: 'JWT' };
    if (lie === 'ec') Object.assign(head, { alg: 'ES256', kid: 'two' });
    if (lie === 'ed') Object.assign(head, { alg: 'EdDSA', kid: 'three' });
    if (lie === 'none') head.alg = 'none';
    if (lie === 'hs') head.alg = 'HS256';
    if (lie === 'hs-key') head.alg = 'HS256';
    if (lie === 'unknown-key') head.kid = 'nine';
    if (lie === 'crit') Object.assign(head, { crit: ['b64'], b64: false });
    const text = `${b64(head)}.${b64(claims)}`;
    const mac = (key) => createHmac('sha256', key).update(text).digest('base64url');
    if (lie === 'none') return `${text}.`;
    if (lie === 'hs') return `${text}.${mac(client.secret)}`;
    if (lie === 'hs-key') return `${text}.${mac(rsa.publicKey.export({ type: 'spki', format: 'pem' }))}`;
    if (lie === 'ec') return `${text}.${sign('sha256', Buffer.from(text), { key: ec.privateKey, dsaEncoding: 'ieee-p1363' }).toString('base64url')}`;
    if (lie === 'ed') return `${text}.${sign(null, Buffer.from(text), ed.privateKey).toString('base64url')}`;
    const signed = sign('sha256', Buffer.from(text), lie === 'signature' ? other.privateKey : rsa.privateKey).toString('base64url');
    // Somebody changes the person after signing.
    if (lie === 'changed') return `${b64(head)}.${b64({ ...claims, sub: 'admin' })}.${signed}`;

    return `${text}.${signed}`;
}

// Microsoft: many organisations behind one address, each with a name of its own, and keys that say for whom they sign.
const PERSONAL = '9188040d-6c67-4c5b-b112-36a304b66dad';
const TENANT = '11111111-2222-4333-8444-555555555555';
const home = generateKeyPairSync('rsa', { modulusLength: 2048 });

function microsoftToken({ who, ask }) {
    const now = Math.floor(Date.now() / 1000);
    const tid = who.tid ?? TENANT;
    const claims = {
        aud: client.id, iss: `${INSIDE}/ms/${lie === 'ms-issuer' ? '99999999-2222-4333-8444-555555555555' : tid}/v2.0`, iat: now, nbf: now, exp: now + 3600,
        name: who.name, nonce: ask.nonce, oid: who.oid ?? '00000000-0000-4000-8000-0000000000a1', preferred_username: who.email, sub: `pairwise-${ask.client_id}-${who.sub}`, tid, ver: '2.0',
        // It is in the token when it is asked for, whatever an administrator has written there. The rest is what a trusting reader would fall for.
        ...(ask.scope.split(' ').includes('email') && { email: who.email, email_verified: true, xms_edov: true, verified_primary_email: [who.email] }),
    };
    if (lie === 'ms-no-tid') delete claims.tid;
    if (lie === 'ms-tid') claims.tid = '../../evil';
    if (lie === 'ms-no-oid') delete claims.oid;
    if (lie === 'audience') claims.aud = 'somebody-else';
    if (lie === 'old') Object.assign(claims, { iat: now - 900, nbf: now - 900, exp: now - 600 });
    if (lie === 'nonce') claims.nonce = 'another';
    // The key for personal accounts signs for an organisation, or the other way round.
    const personal = (tid === PERSONAL) !== (lie === 'ms-other-key');
    const text = `${b64({ typ: 'JWT', alg: 'RS256', kid: lie === 'ms-key-nobody' ? 'nobody' : personal ? 'home' : 'work' })}.${b64(claims)}`;

    return `${text}.${sign('sha256', Buffer.from(text), lie === 'signature' ? other.privateKey : lie === 'ms-key-nobody' || !personal ? rsa.privateKey : home.privateKey).toString('base64url')}`;
}

// Twitch: a bare token, and more only for what "claims" asks and the scopes allow.
function twitchToken({ who, ask }) {
    const now = Math.floor(Date.now() / 1000);
    const wanted = Object.keys(JSON.parse(ask.claims ?? '{}').id_token ?? {});
    const all = { preferred_username: who.name, ...(ask.scope.split(' ').includes('user:read:email') && { email: who.verified ? who.email : null, email_verified: who.verified }) };
    if (lie === 'twitch-unverified') Object.assign(all, { email: who.email, email_verified: false });
    const claims = { aud: client.id, azp: client.id, exp: now + 900, iat: now, iss: `${INSIDE}/twitch/oauth2`, sub: who.sub, nonce: ask.nonce, ...Object.fromEntries(Object.entries(all).filter(([name]) => wanted.includes(name))) };
    if (lie === 'issuer') claims.iss = INSIDE;
    if (lie === 'audience') Object.assign(claims, { aud: 'somebody-else', azp: 'somebody-else' });
    if (lie === 'old') Object.assign(claims, { iat: now - 900, exp: now - 600 });
    if (lie === 'nonce') claims.nonce = 'another';
    if (lie === 'no-sub') delete claims.sub;
    const text = `${b64({ alg: 'RS256', typ: 'JWT', kid: 'one' })}.${b64(claims)}`;

    return `${text}.${sign('sha256', Buffer.from(text), lie === 'signature' ? other.privateKey : rsa.privateKey).toString('base64url')}`;
}

// Steam: OpenID 2.0 without an association, so it keeps the key for itself and is asked about every answer, once (11.4.2).
const NS = 'http://specs.openid.net/auth/2.0';
const steamKey = randomBytes(32);
const answered = new Set();
const steamMac = (fields) => createHmac('sha256', steamKey).update((fields['openid.signed'] ?? '').split(',').map((name) => `${name}:${fields[`openid.${name}`] ?? ''}\n`).join('')).digest('base64');

function steamAnswer(ask) {
    const id = `${lie === 'steam-http' ? INSIDE : INSIDE.replace(/^http:/, 'https:')}/steam/openid/id/${lie === 'steam-group' ? '103582791429521412' : lie === 'steam-letters' ? '7656119796028793x' : (person.steam ?? '76561197960287930')}`;
    const made = new Date(Date.now() - (lie === 'steam-old' ? 600_000 : lie === 'steam-future' ? -600_000 : 0)).toISOString().slice(0, 19);
    const fields = {
        'openid.ns': NS, 'openid.mode': 'id_res', 'openid.op_endpoint': lie === 'steam-endpoint' ? 'https://evil.example/openid/login' : `${INSIDE}/steam/openid/login`,
        'openid.claimed_id': id, 'openid.identity': lie === 'steam-identity' ? id.replace(/\d$/, '1') : id, 'openid.return_to': lie === 'steam-return' ? 'https://evil.example/' : ask['openid.return_to'],
        'openid.response_nonce': lie === 'steam-no-nonce' ? '' : `${made}Z${random()}`, 'openid.assoc_handle': '1234567890',
        'openid.signed': lie === 'steam-unsigned' ? 'signed,op_endpoint,return_to,response_nonce,assoc_handle' : 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
    };
    fields['openid.sig'] = steamMac(fields);
    // Somebody changes the person after signing.
    if (lie === 'steam-changed') fields['openid.claimed_id'] = fields['openid.identity'] = id.replace(/\d$/, '1');
    if (lie === 'steam-missing') delete fields['openid.claimed_id'];

    return fields;
}

const read = (request) =>
    new Promise((done) => {
        let text = '';
        request.on('data', (part) => (text += part)).on('end', () => done(text));
    });

createServer(async (request, response) => {
    const url = new URL(request.url, 'http://x');
    const json = (data, status = 200) => response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));
    const body = await read(request);
    const tenant = /^\/ms\/([^/]+)\//.exec(url.pathname)?.[1];
    const flavour = tenant ? 'ms' : (/^\/(zrzur|plain|gitlab|twitch)\//.exec(url.pathname)?.[1] ?? 'oidc');
    // Every flavour has its own addresses; behind them is the same work.
    const path = flavour === 'oidc' ? url.pathname
        : flavour === 'ms' ? ({ '/v2.0/.well-known/openid-configuration': '/.well-known/openid-configuration', '/oauth2/v2.0/authorize': '/authorize', '/oauth2/v2.0/token': '/token', '/discovery/v2.0/keys': '/keys' }[url.pathname.slice(4 + tenant.length)] ?? '/nothing')
        : flavour === 'gitlab' ? url.pathname.slice(7).replace(/^\/oauth\/discovery\/keys$/, '/keys').replace(/^\/oauth\/(authorize|token|userinfo)$/, '/$1')
        : flavour === 'twitch' ? url.pathname.slice(7).replace(/^\/oauth2/, '')
        : url.pathname.slice(6);
    const bearer = tokens.get((request.headers.authorization ?? '').replace(/^Bearer /, ''));

    // Real browsers cannot reach INSIDE, so the tests put PUBLIC in its place for the one hop that is theirs.
    if (url.pathname === '/steam/openid/' || url.pathname === '/steam/openid') {
        if (lie === 'steam-moved') return response.writeHead(200, { 'Content-Type': 'application/xrds+xml' }).end('<xrds:XRDS><URI>https://elsewhere.example/openid/login</URI></xrds:XRDS>');

        return response.writeHead(200, { 'Content-Type': 'application/xrds+xml;charset=utf-8' }).end(`<?xml version="1.0" encoding="UTF-8"?><xrds:XRDS xmlns:xrds="xri://$xrds" xmlns="xri://$xrd*($v*2.0)"><XRD><Service priority="0"><Type>http://specs.openid.net/auth/2.0/server</Type><URI>${INSIDE}/steam/openid/login</URI></Service></XRD></xrds:XRDS>`);
    }
    if (url.pathname === '/steam/openid/login') {
        const ask = Object.fromEntries(request.method === 'POST' ? new URLSearchParams(body) : url.searchParams);
        if (ask['openid.mode'] === 'check_authentication') {
            seen.steam = (seen.steam ?? 0) + 1;
            if (lie === 'steam-silent') return;
            if (lie === 'steam-error') return response.writeHead(503).end('down');
            if (lie === 'steam-huge') return response.writeHead(200).end(`ns:${NS}\nis_valid:true\n${'x'.repeat(3_000_000)}`);
            const good = Buffer.from(steamMac(ask));
            const said = Buffer.from(ask['openid.sig'] ?? '');
            const valid = lie !== 'steam-refuse' && good.length === said.length && timingSafeEqual(good, said) && !answered.has(ask['openid.response_nonce']);
            answered.add(ask['openid.response_nonce']);
            // Words that only look like a yes.
            const words = { 'steam-almost': 'is_valid:false\nnote:is_valid:true', 'steam-both': 'is_valid:true\nis_valid:false', 'steam-html': '<p>is_valid:true</p>' }[lie];

            return response.writeHead(200, { 'Content-Type': 'text/plain;charset=utf-8' }).end(lie === 'steam-html' ? words : `ns:${NS}\n${words ?? `is_valid:${valid}`}\n`);
        }
        seen.authorize = ask;
        const realm = REDIRECT.replace(/\/extensions\/.*/, '/');
        if (ask['openid.ns'] !== NS || ask['openid.mode'] !== 'checkid_setup' || ask['openid.realm'] !== realm || !ask['openid.return_to']?.startsWith(realm)
            || ask['openid.identity'] !== `${NS}/identifier_select` || ask['openid.claimed_id'] !== `${NS}/identifier_select`) return response.writeHead(400).end('not a request of OpenID 2.0');
        const back = new URL(ask['openid.return_to']);
        const fields = lie === 'denied' ? { 'openid.ns': NS, 'openid.mode': 'cancel' } : lie === 'error' ? { 'openid.ns': NS, 'openid.mode': 'error', 'openid.error': '<b>out of order</b>' } : steamAnswer(ask);
        for (const [name, value] of Object.entries(fields)) back.searchParams.append(name, value);
        if (lie === 'steam-twice') back.searchParams.append('openid.claimed_id', `${INSIDE}/steam/openid/id/76561197960287931`);

        return response.writeHead(302, { Location: String(back) }).end();
    }

    // The test's own remote control.
    if (path === '/control') {
        if (request.method === 'DELETE') reset();
        const asked = body ? JSON.parse(body) : {};
        person = { ...person, ...asked.person };
        if ('lie' in asked) lie = asked.lie;
        if ('redirect' in asked) ours = asked.redirect ?? REDIRECT;

        return json({ person, lie, seen });
    }
    if (path === '/.well-known/openid-configuration') {
        if (lie === 'not-json') return response.writeHead(200, { 'Content-Type': 'text/html' }).end('<h1>Hello</h1>');
        if (lie === 'moved') return response.writeHead(302, { Location: 'http://169.254.169.254/latest' }).end();
        if (lie === 'huge') return response.writeHead(200).end('{"a":"' + 'x'.repeat(3_000_000) + '"}');

        if (flavour === 'ms') {
            // As at the real one: the name of an organisation leads to its number, and two names stand for all of them.
            const named = lie === 'ms-document' ? 'evil' : tenant === 'common' || tenant === 'organizations' ? '{tenantid}' : tenant === 'consumers' ? PERSONAL : tenant.includes('.') ? TENANT : tenant;

            return json({
                issuer: `${INSIDE}/ms/${named}/v2.0`, authorization_endpoint: `${PUBLIC}/ms/${tenant}/oauth2/v2.0/authorize`, token_endpoint: `${INSIDE}/ms/${tenant}/oauth2/v2.0/token`,
                jwks_uri: `${INSIDE}/ms/${tenant}/discovery/v2.0/keys`, userinfo_endpoint: `${INSIDE}/ms/userinfo`, token_endpoint_auth_methods_supported: ['client_secret_post', 'private_key_jwt', 'client_secret_basic'],
                id_token_signing_alg_values_supported: ['RS256'], subject_types_supported: ['pairwise'], scopes_supported: ['openid', 'profile', 'email', 'offline_access'],
            });
        }
        if (flavour === 'gitlab') {
            return json({
                issuer: lie === 'other-name' ? 'https://evil.example' : `${INSIDE}/gitlab`, authorization_endpoint: `${PUBLIC}/gitlab/oauth/authorize`, token_endpoint: `${INSIDE}/gitlab/oauth/token`,
                userinfo_endpoint: `${INSIDE}/gitlab/oauth/userinfo`, jwks_uri: `${INSIDE}/gitlab/oauth/discovery/keys`, code_challenge_methods_supported: ['plain', 'S256'],
                token_endpoint_auth_methods_supported: ['client_secret_basic', 'client_secret_post'], id_token_signing_alg_values_supported: ['RS256'],
            });
        }
        if (flavour === 'twitch') {
            return json({
                issuer: `${INSIDE}/twitch/oauth2`, authorization_endpoint: `${PUBLIC}/twitch/oauth2/authorize`, token_endpoint: `${INSIDE}/twitch/oauth2/token`, userinfo_endpoint: `${INSIDE}/twitch/oauth2/userinfo`,
                jwks_uri: `${INSIDE}/twitch/oauth2/keys`, code_challenge_methods_supported: ['S256'], token_endpoint_auth_methods_supported: ['client_secret_post'], id_token_signing_alg_values_supported: ['RS256'],
            });
        }

        return json({
            issuer: lie === 'other-name' ? 'https://evil.example' : INSIDE,
            authorization_endpoint: lie === 'script' ? 'javascript:alert(1)' : `${lie === 'near' || lie === 'silent' ? INSIDE : PUBLIC}/authorize`,
            token_endpoint: `${INSIDE}/token`,
            userinfo_endpoint: `${INSIDE}/userinfo`,
            jwks_uri: lie === 'inside' ? 'http://127.0.0.1:9000/keys' : `${INSIDE}/keys`,
            code_challenge_methods_supported: ['S256'],
            ...(lie !== 'basic' && { token_endpoint_auth_methods_supported: ['client_secret_post'] }),
        });
    }
    if (path === '/keys' && flavour === 'ms') {
        const many = `${INSIDE}/ms/{tenantid}/v2.0`;
        const only = tenant === 'common' || tenant === 'organizations' || tenant === 'consumers' ? many : `${INSIDE}/ms/${tenant.includes('.') ? TENANT : tenant}/v2.0`;

        return json({ keys: [{ ...jwk(rsa, { kid: 'work', issuer: only }) }, { ...jwk(home, { kid: 'home', issuer: `${INSIDE}/ms/${PERSONAL}/v2.0` }) }, { ...jwk(rsa, { kid: 'nobody' }) }] });
    }
    if (path === '/keys') return json({ keys: lie === 'no-keys' ? [{ kty: 'oct', k: 'AAAA' }] : [jwk(rsa, { kid: 'one', alg: 'RS256' }), jwk(ec, { kid: 'two', alg: 'ES256' }), jwk(ed, { kid: 'three', alg: 'EdDSA' })] });

    if (path === '/authorize' || path === '/oauth2/authorize') {
        const ask = Object.fromEntries(url.searchParams);
        seen.authorize = ask;
        const wrong =
            ask.client_id !== client.id ? 'unknown client'
            : !ask.redirect_uri?.startsWith(ours) ? 'this redirect address is not registered'
            : ask.response_type !== 'code' || !ask.state ? 'response_type and state are needed'
            : ask.code_challenge_method !== 'S256' || !/^[\w-]{43,128}$/.test(ask.code_challenge ?? '') ? 'PKCE with S256 is needed'
            : flavour === 'zrzur' && !(ask.scope ?? '').split(' ').every((one) => ['identify', 'servers.read'].includes(one)) ? 'unknown scope'
            : '';
        // As at a real one: such mistakes are shown here and never sent on.
        if (wrong) return response.writeHead(400, { 'Content-Type': 'text/plain' }).end(wrong);
        if (lie === 'silent') return response.writeHead(200, { 'Content-Type': 'text/html' }).end('<title>Sign in</title>');
        // Nobody is signed in here when no page may be shown.
        if (ask.prompt === 'none') {
            const nobody = new URL(ask.redirect_uri);
            nobody.search = new URLSearchParams({ error: 'login_required', state: ask.state });

            return response.writeHead(302, { Location: String(nobody) }).end();
        }
        const text = (value) => String(value).replace(/[&<>"]/g, (one) => `&#${one.charCodeAt(0)};`);
        const picked = crowd.find((one) => one.sub === ask.who);
        // Only real browsers say this about themselves; the tests are sent straight back.
        if (crowd.length && request.headers['sec-fetch-mode'] === 'navigate' && !picked && !ask.cancel) {
            const to = (name, value) => text(`${url.pathname}${url.search}&${name}=${encodeURIComponent(value)}`);
            const people = crowd.map((one) => `<li><a data-who="${text(one.sub)}" href="${to('who', one.sub)}"><b>${text(one.name)}</b> ${text(one.note)}</a></li>`).join('');

            return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(`<!doctype html><title>Pretended provider</title><meta name="viewport" content="width=device-width"><body style="font:16px/2 sans-serif;padding:2rem"><h1>Who are you?</h1><ul>${people}</ul><p><a id="cancel" href="${to('cancel', 1)}">Do not allow it</a>`);
        }
        const back = new URL(ask.redirect_uri);
        back.searchParams.set('state', ask.state);
        if (lie === 'denied' || ask.cancel) back.searchParams.set('error', 'access_denied');
        else if (lie === 'error') {
            back.searchParams.set('error', 'server_error');
            back.searchParams.set('error_description', '<b>out of order</b>');
        } else {
            const code = random();
            codes.set(code, { ask, who: { ...person, ...picked }, flavour });
            back.searchParams.set('code', code);
        }
        if (lie === 'iss') back.searchParams.set('iss', 'https://evil.example');
        if (lie === 'page') {
            return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(`<title>Pretended provider</title><body style="font:16px sans-serif;padding:3rem"><h1>Pretended provider</h1><p>You are ${text(person.name)}.</p><p><a id="yes" href="${text(back)}">Allow</a>`);
        }

        return response.writeHead(302, { Location: String(back) }).end();
    }
    if (path === '/token' || path === '/oauth2/token') {
        const form = Object.fromEntries(new URLSearchParams(body));
        const basic = Buffer.from((request.headers.authorization ?? '').replace(/^Basic /, ''), 'base64').toString().split(':');
        const secret = lie === 'basic' ? decodeURIComponent(basic[1] ?? '') : form.client_secret;
        seen.token = { ...form, client_secret: undefined, how: request.headers.authorization ? 'basic' : 'post' };
        // Twitch writes its refusals in its own way.
        if (flavour === 'twitch' && (form.client_id !== client.id || secret !== client.secret)) return json({ status: 403, message: 'invalid client secret' }, 403);
        if (lie === 'token-silent') return;
        if (lie === 'token-huge') return response.writeHead(200, { 'Content-Type': 'application/json' }).end(`{"id_token":"${'x'.repeat(3_000_000)}"}`);
        if (lie === 'token-html') return response.writeHead(502, { 'Content-Type': 'text/html' }).end('<h1>Bad gateway</h1>');
        if (form.client_id !== client.id || secret !== client.secret) return json({ error: 'invalid_client', error_description: 'client authentication failed' }, 401);
        const entry = codes.get(form.code);
        codes.delete(form.code);
        if (!entry || entry.ask.redirect_uri !== form.redirect_uri) return json({ error: 'invalid_grant', error_description: 'the code is unknown' }, 400);
        if (createHash('sha256').update(form.code_verifier ?? '').digest('base64url') !== entry.ask.code_challenge) return json({ error: 'invalid_grant', error_description: 'PKCE does not fit' }, 400);
        const access = random();
        tokens.set(access, { ...entry, scopes: (entry.ask.scope ?? '').split(' ') });

        return json({
            access_token: access,
            token_type: 'Bearer',
            expires_in: 3600,
            ...(flavour === 'ms' && { id_token: microsoftToken(entry) }),
            ...(flavour === 'twitch' && { refresh_token: random(), scope: (entry.ask.scope ?? '').split(' '), ...(lie !== 'no-id-token' && { id_token: twitchToken(entry) }) }),
            ...((flavour === 'oidc' || flavour === 'gitlab') && lie !== 'no-id-token' && { id_token: idToken({ who: entry.who, nonce: entry.ask.nonce, scope: entry.ask.scope, name: flavour === 'gitlab' ? `${INSIDE}/gitlab` : INSIDE, exact: flavour === 'gitlab' }) }),
        });
    }
    if (path === '/oauth2/revoke') {
        tokens.delete(new URLSearchParams(body).get('token'));
        seen.revoked++;

        return json({});
    }
    if (!bearer) return json({ error: 'invalid_token' }, 401);
    const { who, scopes } = bearer;
    if (path === '/userinfo') return json({ sub: lie === 'other-info' ? 'somebody' : who.sub, name: who.name, ...((flavour !== 'gitlab' || scopes.includes('email')) && { email: who.email, email_verified: who.verified }) });
    if (path === '/oauth2/@me' && scopes.includes('identify')) return json({ _id: who.sub, username: who.username, discriminator: '0001', display_name: who.name });
    if (path === '/oauth2/@me/servers' && scopes.includes('servers.read')) return json(who.servers.map((_id) => ({ _id, name: 'A server', owner: false, can_manage: false, permissions: '0' })));
    if (path === '/me') return json({ user: { id: Number(who.sub) || who.sub, name: who.name, email: who.email, email_ok: who.verified } });
    json({ error: 'not_found' }, 404);
}).listen(Number(PORT), () => console.log(`Pretended provider at ${PUBLIC}`));
// This one takes every call and never answers.
createServer(() => {}).listen(8082);
