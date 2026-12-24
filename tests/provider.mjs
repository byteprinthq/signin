// A pretended provider for tests: OpenID Connect at /, a Zrzur-like one at /zrzur, a plain OAuth 2 one at /plain.
// It checks what a real one checks (exact redirect address, PKCE, one use per code, client secret) and can be told to lie.
// The issuer is the name the panel knows it by (INSIDE); the browser goes to PUBLIC. See compose.yml.
import { createServer } from 'node:http';
import { createHash, createHmac, generateKeyPairSync, randomBytes, sign } from 'node:crypto';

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

function idToken({ who, nonce }) {
    const now = Math.floor(Date.now() / 1000);
    const claims = { iss: lie === 'issuer' ? 'https://evil.example' : INSIDE, aud: client.id, sub: who.sub, nonce, iat: now, exp: now + 300, name: who.name, preferred_username: who.username };
    if (lie !== 'email-elsewhere') Object.assign(claims, { email: who.email, email_verified: who.verified });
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

const read = (request) =>
    new Promise((done) => {
        let text = '';
        request.on('data', (part) => (text += part)).on('end', () => done(text));
    });

createServer(async (request, response) => {
    const url = new URL(request.url, 'http://x');
    const json = (data, status = 200) => response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));
    const body = await read(request);
    const flavour = url.pathname.startsWith('/zrzur/') ? 'zrzur' : url.pathname.startsWith('/plain/') ? 'plain' : 'oidc';
    const path = flavour === 'oidc' ? url.pathname : url.pathname.slice(6);
    const bearer = tokens.get((request.headers.authorization ?? '').replace(/^Bearer /, ''));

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
            ...(flavour === 'oidc' && lie !== 'no-id-token' && { id_token: idToken({ who: entry.who, nonce: entry.ask.nonce }) }),
        });
    }
    if (path === '/oauth2/revoke') {
        tokens.delete(new URLSearchParams(body).get('token'));
        seen.revoked++;

        return json({});
    }
    if (!bearer) return json({ error: 'invalid_token' }, 401);
    const { who, scopes } = bearer;
    if (path === '/userinfo') return json({ sub: lie === 'other-info' ? 'somebody' : who.sub, email: who.email, email_verified: who.verified, name: who.name });
    if (path === '/oauth2/@me' && scopes.includes('identify')) return json({ _id: who.sub, username: who.username, discriminator: '0001', display_name: who.name });
    if (path === '/oauth2/@me/servers' && scopes.includes('servers.read')) return json(who.servers.map((_id) => ({ _id, name: 'A server', owner: false, can_manage: false, permissions: '0' })));
    if (path === '/me') return json({ user: { id: Number(who.sub) || who.sub, name: who.name, email: who.email, email_ok: who.verified } });
    json({ error: 'not_found' }, 404);
}).listen(Number(PORT), () => console.log(`Pretended provider at ${PUBLIC}`));
// This one takes every call and never answers.
createServer(() => {}).listen(8082);
