// Walks every way in with pretended browsers: right ones, wrong ones, and people who should not get in.
//   docker compose -f tests/compose.yml up -d --wait, install the extension there, then: node tests/flow.mjs [part of a name]
import { execFileSync, spawn } from 'node:child_process';
import { createHash, generateKeyPairSync, randomBytes, sign } from 'node:crypto';
import dns from 'node:dns';
import { createInterface } from 'node:readline';

// Browsers know that every name under .localhost is this computer; Node asks the system, which may not.
const { lookup } = dns;
dns.lookup = (name, options, done) => lookup(name.endsWith('.localhost') ? '127.0.0.1' : name, options, done);

// A name of its own, because cookies do not care about ports: another panel on localhost would share them.
// tests/look.sh gives another panel its own addresses; then they stand in these variables.
const { PANEL_HOST = 'signin.localhost', PANEL_PORT = '58219', PROVIDER_PORT = '58229', PROJECT = 'signin-tests' } = process.env;
const panel = `http://${PANEL_HOST}:${PANEL_PORT}`;
const provider = `http://localhost:${PROVIDER_PORT}`;
const inside = 'http://provider:8080';
const box = `${PROJECT}-panel-1`;
const env = { ...process.env, MSYS_NO_PATHCONV: '1' };
execFileSync('docker', ['cp', new URL('tool.php', import.meta.url).pathname.replace(/^\/(\w:)/, '$1'), `${box}:/tmp/signin-tool.php`], { env, stdio: 'ignore' });
// One process for all questions: starting one for each takes too long on a busy computer.
const helper = spawn('docker', ['exec', '-i', '-u', 'nginx', box, 'php', '/tmp/signin-tool.php'], { env, stdio: ['pipe', 'pipe', 'inherit'] });
const answers = createInterface({ input: helper.stdout })[Symbol.asyncIterator]();
const tool = async (what, asked = {}) => {
    helper.stdin.write(`${JSON.stringify({ do: what, ...asked })}\n`);
    const { value } = await answers.next();
    if (!value?.startsWith('OK ')) throw new Error(`tool ${what}: ${value}`);

    return JSON.parse(value.slice(3));
};
const rows = (sql, ...values) => tool('rows', { sql, with: values });
/** Forgets all counters, as if time had passed. The sessions lie elsewhere. */
const calm = () => tool('calm');

let count = 0;
let wrong = 0;
const is = (what, want, got) => {
    count++;
    if (JSON.stringify(want) === JSON.stringify(got)) return;
    wrong++;
    console.log(`WRONG ${part}: ${what}\n   wanted ${JSON.stringify(want)}\n   got    ${JSON.stringify(got)}`);
};
let part = '';

/** A browser: keeps cookies, does not follow by itself. */
class Browser {
    jar = new Map();

    constructor(home = panel) {
        this.home = home;
    }

    async ask(method, url, body, headers = {}) {
        const full = url.startsWith('http') ? url : this.home + url;
        const own = full.startsWith(this.home);
        const answer = await fetch(full, {
            method,
            redirect: 'manual',
            headers: {
                Accept: 'application/json',
                ...(own && { Cookie: [...this.jar].map(([name, value]) => `${name}=${value}`).join('; '), Origin: this.home, Referer: `${this.home}/` }),
                ...(own && this.jar.has('XSRF-TOKEN') && { 'X-XSRF-TOKEN': decodeURIComponent(this.jar.get('XSRF-TOKEN')) }),
                ...(body !== undefined && { 'Content-Type': 'application/json' }),
                ...headers,
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        if (own) for (const cookie of answer.headers.getSetCookie()) {
            const [, name, value] = /^([^=]+)=([^;]*)/.exec(cookie);
            this.jar.set(name, value);
        }
        const text = await answer.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch {
            data = null;
        }

        return { status: answer.status, to: answer.headers.get('location'), data, text, headers: answer.headers };
    }
    get(url) {
        return this.ask('GET', url);
    }
    async post(url, body = {}, method = 'POST') {
        if (!this.jar.has('XSRF-TOKEN')) await this.get('/sanctum/csrf-cookie');

        return this.ask(method, url, body);
    }
    async password(user, password = 'only-for-tests-1') {
        return this.post('/auth/login', { user, password });
    }
    /** Presses the button and allows it at the provider. Gives the answer of the panel to the way back. */
    async walk(path, body) {
        const left = await this.post(path, body);
        if (left.status !== 200) return left;
        // Steam has one address for people and for the panel, and here people cannot reach the one of the panel.
        const allowed = await fetch(left.data.url.replace(inside, provider), { redirect: 'manual' });
        this.last = { sent: left.data.url, back: allowed.headers.get('location'), refused: allowed.status === 400 ? await allowed.text() : '' };

        return this.last.back ? this.get(this.last.back) : { status: allowed.status, text: this.last.refused };
    }
    enter(slug, body) {
        return this.walk(`/extensions/signin/go/${slug}`, body);
    }
    async state() {
        return (await this.get('/extensions/signin/state')).data;
    }
    async who() {
        return (await this.get('/api/client/account')).data?.attributes?.username ?? null;
    }
}

const control = async (body, method = 'POST') => (await fetch(`${provider}/control`, { method, body: body && JSON.stringify(body) })).json();
const api = '/api/admin/extensions/signin';
let admin;
const oidc = { kind: 'oidc', slug: 'oidc', label: 'Our house', client_id: 'panel', client_secret: 'only-for-tests', enabled: true, addresses: { issuer: inside } };
const zrzur = { kind: 'zrzur', slug: 'zrzur', label: 'Zrzur', client_id: 'panel', client_secret: 'only-for-tests', enabled: true, addresses: { app: `${provider}/zrzur`, api: `${inside}/zrzur` } };
const plain = {
    kind: 'oauth', slug: 'oauth', label: 'Shop', client_id: 'panel', client_secret: 'only-for-tests', enabled: true,
    addresses: { authorize: `${provider}/plain/authorize`, token: `${inside}/plain/token`, profile: `${inside}/plain/me` },
    fields: { scopes: 'profile', id: 'user.id', name: 'user.name', email: 'user.email', verified: 'user.email_ok' },
};
const add = async (what, more = {}) => {
    const { status, data, text } = await admin.post(`${api}/providers`, { ...what, ...more });
    if (status >= 300) throw new Error(`The provider was not made: ${status} ${text.slice(0, 400)}`);

    return data;
};
const change = (one, body) => admin.post(`${api}/providers/${one.id}`, body, 'PATCH');
const message = async (browser) => (await browser.state())?.message?.why ?? null;
const log = (event) => rows('select event, properties from activity_logs where event = ? order by id', event);

/** The newest letter to somebody. The panel's queue needs a moment. */
const letter = async (to, word, number = 1) => {
    for (let i = 0; i < 40; i++) {
        const found = (await tool('letters', { to })).filter(({ subject }) => subject.includes(word));
        if (found.length >= number) return found.at(-1);
        await new Promise((done) => setTimeout(done, 1000));
    }
};

/** Microsoft, Twitch and Steam have one address, which the owner page does not take. Here the pretended ones are put into the table. */
const labels = { microsoft: 'Microsoft', twitch: 'Twitch', steam: 'Steam' };
const pretend = async (kind, addresses) => {
    const one = await add({ kind, slug: kind, label: labels[kind], enabled: true, ...(kind !== 'steam' && { client_id: 'panel', client_secret: 'only-for-tests' }) });
    await tool('run', { sql: 'update signin_providers set addresses = ? where id = ?', with: [JSON.stringify(addresses), one.id] });

    return one;
};
const lastProblem = async (one) => (await admin.get(api)).data.providers.find(({ id }) => id === one.id)?.last_problem?.why ?? null;

/** Links mira and gives her browser back. */
const linkMira = async (slug) => {
    await calm();
    const mira = new Browser();
    await mira.password('mira');
    await mira.walk(`/extensions/signin/account/link/${slug}`, { password: 'only-for-tests-1' });

    return mira;
};

/** Comes back from a provider as this person, in a browser of their own. */
const enterAs = async (slug, person = {}) => {
    await calm();
    await control({ person });
    const browser = new Browser();
    await browser.enter(slug);

    return browser;
};

/** One lie after another: nobody may come in, soon enough, and the owner reads why. */
const lies = async (one, cases) => {
    for (const [lie, want] of Object.entries(cases)) {
        await tool('run', { sql: 'update signin_providers set last_problem = null' });
        await control({ lie });
        const from = Date.now();
        const browser = await enterAs(one.slug);
        is(`${one.kind} ${lie}`, [null, want, true], [await browser.who(), await lastProblem(one), Date.now() - from < 25000]);
    }
    await control({ lie: '' });
};
const checked = async (one) => (await admin.post(`${api}/providers/${one.id}/check`)).data.lines.map(({ tone, why }) => `${tone} ${why}`);

/** The few things of CBOR a device writes: numbers, bytes, text and maps. */
const cbor = (value) => {
    const head = (kind, size) => size < 24 ? Buffer.from([(kind << 5) | size]) : size < 256 ? Buffer.from([(kind << 5) | 24, size]) : Buffer.from([(kind << 5) | 25, size >> 8, size & 255]);
    if (typeof value === 'number') return value < 0 ? head(1, -1 - value) : head(0, value);
    if (Buffer.isBuffer(value)) return Buffer.concat([head(2, value.length), value]);
    if (typeof value === 'string') return Buffer.concat([head(3, Buffer.byteLength(value)), Buffer.from(value)]);

    return Buffer.concat([head(5, value.size), ...[...value].flatMap(([name, one]) => [cbor(name), cbor(one)])]);
};
const digest = (what) => createHash('sha256').update(what).digest();

/** A pretended security key, or a phone whose passkeys are copied to others and which does not count. It can also lie. */
class Device {
    id = randomBytes(24);
    count = 0;

    constructor(flags = 0x05, counts = true) {
        Object.assign(this, { flags, counts, ...generateKeyPairSync('ec', { namedCurve: 'P-256' }) });
    }
    said(type, challenge, lie) {
        return Buffer.from(JSON.stringify({ type: lie.type ?? type, challenge: lie.challenge ?? challenge, origin: lie.origin ?? panel, crossOrigin: false, ...lie.client }));
    }
    data(rp, flags, count, rest = Buffer.alloc(0)) {
        const number = Buffer.alloc(4);
        number.writeUInt32BE(count);

        return Buffer.concat([digest(rp), Buffer.from([flags]), number, rest]);
    }
    make(asked, lie = {}) {
        this.handle = asked.user.id;
        const { x, y } = this.publicKey.export({ format: 'jwk' });
        const key = cbor(new Map([[1, 2], [3, -7], [-1, 1], [-2, Buffer.from(x, 'base64url')], [-3, Buffer.from(y, 'base64url')]]));
        const device = this.data(lie.rp ?? asked.rp.id, lie.flags ?? this.flags | 0x40, this.count, Buffer.concat([Buffer.alloc(16), Buffer.from([0, this.id.length]), this.id, key]));

        return { client: this.said('webauthn.create', asked.challenge, lie).toString('base64url'), attestation: cbor(new Map([['fmt', 'none'], ['attStmt', new Map()], ['authData', device]])).toString('base64url'), transports: ['internal', 'made-up'] };
    }
    use(asked, lie = {}) {
        // A lie is told by somebody else, so the real device counts on from where it was.
        const count = lie.count ?? (this.counts ? (Object.keys(lie).length ? this.count + 1 : ++this.count) : 0);
        const device = this.data(lie.rp ?? asked.rpId, lie.flags ?? this.flags, count);
        const client = this.said('webauthn.get', asked.challenge, lie);
        const signature = sign('sha256', Buffer.concat([device, digest(client)]), this.privateKey);
        if (lie.late) device[36] += 1;

        return { id: this.id.toString('base64url'), client: client.toString('base64url'), device: device.toString('base64url'), signature: signature.toString('base64url'), person: this.handle };
    }
}

const parts = {
    async 'a linked person signs in and out'() {
        await add(oidc);
        const mira = new Browser();
        await mira.password('mira');
        is('link needs the password', ['need_password', 403], await mira.post('/extensions/signin/account/link/oidc').then(({ data, status }) => [data.problem, status]));
        is('wrong password', 'wrong_password', (await mira.post('/extensions/signin/account/link/oidc', { password: 'x' })).data.problem);
        const back = await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        is('back on the account page', '/account#signin', back.to?.replace(panel, ''));
        is('told once', ['linked', null], [await message(mira), await message(mira)]);
        const again = new Browser();
        const old = [...again.jar.values()];
        const signed = await again.enter('oidc', { redirect: '/server/abc' });
        is('sent to where they wanted', '/server/abc', signed.to?.replace(panel, ''));
        is('who', 'mira', await again.who());
        is('cookie is new', false, old.includes([...again.jar.values()].join()));
        is('used', true, (await again.get('/extensions/signin/account')).data.links[0].used !== null);
        is('sign-in is in the log', 1, (await log('signin:login')).length);
        is('link is in the log', 1, (await log('signin:link')).length);
        is('nothing secret in the tables', 0, (await rows("select * from signin_links where subject like '%ada%'")).length);
        const sent = new URL(again.last.sent).searchParams;
        is('PKCE', ['S256', 43], [sent.get('code_challenge_method'), sent.get('code_challenge').length]);
        is('no address asked for', 'openid profile', sent.get('scope'));
        is('letter about the link', true, (await letter('mira@example.test', 'can now open your account')) !== undefined);
    },
    async 'an answer counts once and only in its own browser'() {
        await add(oidc);
        await tool('run', { sql: 'delete from signin_links' });
        const mira = new Browser();
        await mira.password('mira');
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        const one = new Browser();
        const left = await one.post('/extensions/signin/go/oidc');
        const back = (await fetch(left.data.url, { redirect: 'manual' })).headers.get('location');
        const thief = new Browser();
        await thief.get('/auth/login');
        await thief.get(back);
        is('foreign browser stays out', [null, 'expired'], [await thief.who(), await message(thief)]);
        await one.get(back);
        is('own browser gets in', 'mira', await one.who());
        await one.post('/auth/logout');
        await one.get(back);
        is('second time', [null, 'expired'], [await one.who(), await message(one)]);
        const other = new Browser();
        await other.post('/extensions/signin/go/oidc');
        await other.get('/extensions/signin/back/oidc?code=x&state=made-up');
        is('made up state', 'expired', await message(other));
        await other.get('/extensions/signin/back/oidc');
        is('nothing at all', 'expired', await message(other));
        await other.get('/extensions/signin/back/oidc?state[]=a&code[]=b');
        is('lists instead of words', 'expired', await message(other));
        await other.get('/extensions/signin/back/unknown?state=a&code=b');
        is('unknown provider', 'expired', await message(other));
        // The answer of one provider at the address of another.
        await add(oidc, { slug: 'oidc-2', label: 'Second' });
        const mixed = new Browser();
        const start = await mixed.post('/extensions/signin/go/oidc');
        const answer = (await fetch(start.data.url, { redirect: 'manual' })).headers.get('location');
        await mixed.get(answer.replace('/back/oidc', '/back/oidc-2'));
        is('mixed up providers', [null, 'expired'], [await mixed.who(), await message(mixed)]);
    },
    async 'lies of a provider are found'() {
        const one = await add(oidc, { rules: { create: true } });
        const lies = {
            signature: 'token_signature', changed: 'token_signature', none: 'token_shape', hs: 'token_algorithm', 'hs-key': 'token_algorithm', issuer: 'token_issuer', audience: 'token_audience', party: 'token_audience',
            old: 'token_time', future: 'token_time', nonce: 'token_nonce', 'no-nonce': 'token_nonce', 'no-sub': 'no_id', 'unknown-key': 'token_key', crit: 'token_shape', 'no-id-token': 'no_id_token', iss: 'token_issuer', 'token-html': 'not_json', error: 'sent_back',
        };
        for (const [lie, why] of Object.entries(lies)) {
            await control({ lie });
            await calm();
            const browser = new Browser();
            await browser.enter('oidc');
            is(`${lie}: nobody is in, and the person is told little`, [null, 'provider_failed'], [await browser.who(), await message(browser)]);
            is(`${lie}: the owner can read why`, why, (await admin.get(api)).data.providers[0].last_problem?.why);
        }
        is('no accounts were made', 4, (await rows('select id from users')).length);
        is('refusals are in the log', Object.keys(lies).length, (await log('signin:refused')).length);
        for (const lie of ['ec', 'ed', 'basic']) {
            await control({ lie, person: { sub: `p-${lie}`, email: `${lie}@example.test`, username: `p-${lie}` } });
            await calm();
            const browser = new Browser();
            await browser.enter('oidc');
            is(`${lie} is no lie`, `p-${lie}`, await browser.who());
        }
        is('no problem left', null, (await admin.get(api)).data.providers[0].last_problem);
        await control({ lie: 'denied' });
        const no = new Browser();
        await no.enter('oidc');
        is('said no', 'denied', await message(no));
        await control({ lie: '' });
        await change(one, { client_secret: 'wrong' });
        const browser = new Browser();
        await browser.enter('oidc');
        is('wrong secret', ['provider_failed', 'client_refused'], [await message(browser), (await admin.get(api)).data.providers[0].last_problem?.why]);
    },
    async 'the second step of the panel is asked'() {
        await add(oidc);
        const theo = new Browser();
        const first = await theo.password('theo');
        await theo.post('/auth/login/checkpoint', { confirmation_token: first.data.data.confirmation_token, authentication_code: (await tool('totp')) });
        is('in with both', 'theo', await theo.who());
        await theo.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        await calm();
        // The panel takes each code once; this is the next one, as far as it can tell.
        await tool('run', { sql: 'update users set totp_authenticated_at = null' });
        const again = new Browser();
        const back = await again.enter('oidc', { redirect: '/account' });
        is('not in yet', null, await again.who());
        is('back at the sign-in page', '/auth/login?redirect=%2Faccount#signin', back.to?.replace(panel, ''));
        is('nothing used yet', null, (await rows('select last_used_at from signin_links'))[0].last_used_at);
        const { checkpoint } = await again.state();
        is('a word for the second step', 'string', typeof checkpoint);
        is('wrong code', [400, null], [(await again.post('/auth/login/checkpoint', { confirmation_token: checkpoint, authentication_code: '000000' })).status, await again.who()]);
        const other = new Browser();
        await other.post('/auth/login/checkpoint', { confirmation_token: checkpoint, authentication_code: (await tool('totp')) });
        is('the word is worth nothing elsewhere', null, await other.who());
        const last = (await again.state()).checkpoint ?? checkpoint;
        const done = await again.post('/auth/login/checkpoint', { confirmation_token: last, authentication_code: (await tool('totp')) });
        is('in after both', [200, 'theo'], [done.status, await again.who()]);
        is('used now', true, (await rows('select last_used_at from signin_links'))[0].last_used_at !== null);
    },
    async 'an e-mail address is no key by itself'() {
        const one = await add(oidc);
        await control({ person: { email: 'mira@example.test' } });
        const enter = async () => {
            await calm();
            const browser = new Browser();
            await browser.enter('oidc');

            const state = await browser.state();

            // Recognised means: asked for proofs, never in.
            return [state?.person?.link ? 'asked' : await browser.who(), state?.message?.why ?? null];
        };
        is('off at first', [null, 'unknown_person'], await enter());
        await change(one, { rules: { create: true } });
        is('new accounts do not take over', [null, 'link_by_hand'], await enter());
        await control({ person: { verified: false } });
        await change(one, { rules: { link_by_email: true, create: false } });
        is('not verified', [null, 'unknown_person'], await enter());
        for (const said of ['true', 1, 'yes', null, ['true']]) {
            await control({ person: { verified: said } });
            is(`verified as ${JSON.stringify(said)}`, said === 'true' ? 'asked' : null, (await enter())[0]);
        }
        await control({ person: { email: 'olaf@example.test', verified: true } });
        is('never an administrator', [null, 'link_by_hand'], await enter());
        for (const email of ['mirá@example.test', 'mira@example.test ', ' mira@example.test', 'mira@éxample.test', ['mira@example.test'], 'ｍira@example.test']) {
            await control({ person: { email } });
            is(`near miss ${JSON.stringify(email)}`, null, (await enter())[0]);
        }
        await control({ person: { email: 'MIRA@Example.test' } });
        is('verified and the same', 'asked', (await enter())[0]);
        await tool('run', { sql: "insert into signin_links (provider_id, user_id, subject, name) select ?, id, 'x', 'Other' from users where username = 'mira'", with: [one.id] });
        is('second person with the same address', [null, 'link_by_hand'], await enter());
    },
    async 'new accounts by the rules'() {
        const one = await add(oidc, { rules: { create: true, domains: ['house.test'] } });
        const enter = async (more) => {
            await calm();
            await control({ person: more });
            const browser = new Browser();
            await browser.enter('oidc');

            return browser;
        };
        is('wrong domain', 'domain_missing', await message(await enter({ email: 'ada@example.test' })));
        is('domain at the end only', 'domain_missing', await message(await enter({ email: 'ada@nothouse.test' })));
        is('part of a domain', 'domain_missing', await message(await enter({ email: 'ada@sub.house.test' })));
        const ada = await enter({ email: 'Ada@House.test', name: 'Ada <b>Example', username: 'Ada' });
        is('made', 'ada', await ada.who());
        const [user] = (await rows('select id, email, name_first, name_last, root_admin from users where username = ?', 'ada'));
        is('as said', ['ada@house.test', 'Ada', false], [user.email, user.name_first, Boolean(user.root_admin)]);
        is('in the log', 1, (await log('signin:create')).length);
        is('no password known', false, (await ada.get('/extensions/signin/account')).data.password);
        is('admin pages stay shut', 403, (await ada.get(api)).status);
        is('the same person again', 'ada', await (await enter({ email: 'ada@house.test' })).who());
        is('no second account', 5, (await rows('select id from users')).length);
        const second = await enter({ sub: 'ada-2', email: 'ada2@house.test', username: 'ada', name: 'Ada' });
        is('name is taken', 'ada-2', await second.who());
        await change(one, { rules: { name: 'email' } });
        is('name from the address', 'eve.long', await (await enter({ sub: 'eve', email: 'eve.long@house.test' })).who());
        await change(one, { rules: { name: 'neutral' } });
        is('neutral name', true, /^user-[a-z0-9]{8}$/.test(await (await enter({ sub: 'kai', email: 'kai@house.test' })).who()));
        // The last way in stays.
        const [link] = (await ada.get('/extensions/signin/account')).data.links;
        is('last way in', 'last_way', (await ada.post(`/extensions/signin/account/links/${link.id}`, {}, 'DELETE')).data?.problem);
        is('letter to choose a password', 200, (await ada.post('/extensions/signin/account/password')).status);
        // Deleted people do not come back into their old account.
        const [{ id }] = (await rows('select id from users where username = ?', 'ada'));
        is('deleted by the owner', 204, (await admin.post(`/api/application/users/${id}`, undefined, 'DELETE')).status);
        is('links are gone with them', 0, (await rows('select id from signin_links where user_id = ?', id)).length);
        is('session is worth nothing', null, await ada.who());
        // Switched off in the middle.
        const browser = new Browser();
        const left = await browser.post('/extensions/signin/go/oidc');
        await change(one, { enabled: false });
        await browser.get((await fetch(left.data.url, { redirect: 'manual' })).headers.get('location'));
        is('switched off on the way', [null, 'provider_off'], [await browser.who(), await message(browser)]);
        is('no button, no way', ['provider_gone', 404], await browser.post('/extensions/signin/go/oidc').then(({ data, status }) => [data.problem, status]));
    },
    async 'Zrzur Bot learns who is who'() {
        const one = await add(zrzur);
        const [id, other] = ['01ARZ3NDEKTSV4RRFFQ69G5FAA', '01ARZ3NDEKTSV4RRFFQ69G5FBB'];
        const asks = (username, number = id, at = `${inside}/zrzur`) => tool('zrzur', { username, id: number, api: at });
        is('nobody yet', { of: null, user: null }, await asks('mira'));
        await control({ person: { sub: id, name: 'Mira', username: 'mira' } });
        const mira = new Browser();
        await mira.password('mira');
        await mira.walk('/extensions/signin/account/link/zrzur', { password: 'only-for-tests-1' });
        is('both ways', { of: { id, name: 'Mira' }, user: 'mira' }, await asks('mira'));
        is('nobody else', { of: null, user: null }, await asks('theo', other));
        is('not for a bot at another Zrzur', { of: null, user: null }, await asks('mira', id, 'https://api.zrzur.com'));
        is('encrypted', false, JSON.stringify(await rows('select * from signin_links')).includes(id));
        is('never told to the browser', false, (await mira.get('/extensions/signin/account')).text.includes(id) || (await admin.get(`${api}/providers/${one.id}/people`)).text.includes(id));
        // A link from before the number was kept.
        await tool('run', { sql: 'update signin_links set zrzur_id = null' });
        is('an old link, by the hash', { of: null, user: 'mira' }, await asks('mira'));
        const again = new Browser();
        await again.enter('zrzur');
        is('complete after the next sign-in', { of: { id, name: 'Mira' }, user: 'mira' }, await asks('mira'));
        await tool('run', { sql: "update signin_links set zrzur_id = 'broken'" });
        is('a key that no longer fits', { of: null, user: 'mira' }, await asks('mira'));
        const { links } = (await mira.get('/extensions/signin/account')).data;
        await mira.post(`/extensions/signin/account/links/${links[0].id}`, { password: 'only-for-tests-1' }, 'DELETE');
        is('gone at once with the link', { of: null, user: null }, await asks('mira'));
        // The others are known by a hash only.
        await add(oidc);
        await control({ person: { sub: 'mira-1', name: 'Mira', username: 'mira' } });
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        is('nothing kept for others', [{ zrzur_id: null }], await rows('select zrzur_id from signin_links'));
    },
    async 'Zrzur gives no address'() {
        const one = await add(zrzur, { rules: { create: true, servers: ['01ARZ3NDEKTSV4RRFFQ69G5FAV'] } });
        const enter = async (more = {}) => {
            await calm();
            await control({ person: { sub: '01ARZ3NDEKTSV4RRFFQ69G5FAA', name: 'Nour', username: 'nour', ...more } });
            const browser = new Browser();
            await browser.enter('zrzur');

            return browser;
        };
        let nour = await enter({ servers: ['01ARZ3NDEKTSV4RRFFQ69G5FXX'] });
        is('not on the server', 'server_missing', await message(nour));
        nour = await enter({ servers: ['01ARZ3NDEKTSV4RRFFQ69G5FXX', '01ARZ3NDEKTSV4RRFFQ69G5FAV'] });
        is('scopes', 'identify servers.read', new URL(nour.last.sent).searchParams.get('scope'));
        is('not in yet', null, await nour.who());
        is('token is given back', true, (await control({})).seen.revoked > 0);
        const { person } = await nour.state();
        is('asked for an address', ['Nour', '', false], [person?.name, person?.email, person?.sent]);
        const say = (path, body) => nour.post(`/extensions/signin/person/${path}`, body);
        for (const email of ['', 'nour', 'nour@', ['a@b.test'], 'no ur@example.test', 'nöur@example.test', `${'a'.repeat(250)}@example.test`]) is(`address ${JSON.stringify(email).slice(0, 30)}`, 422, (await say('email', { email })).status);
        is('code before the letter', 'code_old', (await say('code', { code: '123456' })).data.problem);
        is('letter goes out', { sent: true }, (await say('email', { email: 'Nour@example.test' })).data);
        const { code } = (await letter('nour@example.test', 'code')) ?? {};
        is('six digits', 6, code?.length);
        const bad = code === '111111' ? '222222' : '111111';
        is('wrong code', ['code_wrong', null], [(await say('code', { code: bad })).data.problem, await nour.who()]);
        const other = new Browser();
        is('code in another browser', 'expired', (await other.post('/extensions/signin/person/code', { code })).data.problem);
        is('right code', true, (await say('code', { code: `${code.slice(0, 3)} ${code.slice(3)}` })).data.complete);
        is('in', 'nour', await nour.who());
        is('address stored', 'nour@example.test', (await rows('select email from users where username = ?', 'nour'))[0].email);
        is('code counts once', true, (await say('code', { code })).status >= 400);
        // Not on the server any more, and the owner does not mind.
        await change(one, { rules: { again: false } });
        await (await enter({ servers: [] })).who().then((who) => is('an account stays usable', 'nour', who));
        // Somebody else's address
        nour = await enter({ sub: '01ARZ3NDEKTSV4RRFFQ69G5FAB', servers: ['01ARZ3NDEKTSV4RRFFQ69G5FAV'], username: 'liar' });
        is('the answer does not tell', { sent: true }, (await say('email', { email: 'olaf@example.test' })).data);
        const warned = await letter('olaf@example.test', 'already');
        is('the letter does', [true, null], [warned !== undefined, warned?.code]);
        is('guess', 'code_wrong', (await say('code', { code: '000000' })).data.problem);
        // Guessing stops.
        await say('email', { email: 'liar@example.test' });
        const answers = [];
        for (let i = 0; i < 7; i++) answers.push((await say('code', { code: `90000${i}` })).data.problem);
        is('five guesses', ['code_wrong', 'code_wrong', 'code_wrong', 'code_wrong', 'code_wrong', 'code_old', 'code_old'], answers);
        await calm();
        const mails = [];
        for (let i = 0; i < 5; i++) mails.push((await say('email', { email: `liar${i}@example.test` })).status);
        is('four letters an hour', [200, 200, 200, 200, 429], mails);
        is('leave', [204, null], [(await nour.post('/extensions/signin/person', {}, 'DELETE')).status, (await nour.state()).person]);
        await change(one, { rules: { servers: [] } });
        await enter({ sub: '01ARZ3NDEKTSV4RRFFQ69G5FAC' }).then((browser) => is('only identify without servers', 'identify', new URL(browser.last.sent).searchParams.get('scope')));
    },
    async 'plain OAuth 2'() {
        const one = await add(plain, { rules: { create: true } });
        await control({ person: { sub: '42', email: 'shop@example.test', username: 'x', name: 'Shop Person' } });
        const browser = new Browser();
        await browser.enter('oauth');
        is('in', 'shop-person', await browser.who());
        is('number as id cannot change', 'basis_in_use', (await change(one, { fields: { ...plain.fields, id: 'user.email' } })).data.problem);
        await control({ person: { sub: '43', email: 'other@example.test', verified: 'maybe' } });
        const unsure = new Browser();
        await unsure.enter('oauth');
        is('unclear address has to be confirmed', [null, 'other@example.test'], [await unsure.who(), (await unsure.state()).person?.email]);
        await change(one, { fields: { ...plain.fields, name: 'nowhere.at.all' } });
        await control({ person: { sub: '' } });
        const nobody = new Browser();
        await nobody.enter('oauth');
        is('no id', 'no_id', (await admin.get(api)).data.providers[0].last_problem?.why);
    },
    async 'own account page'() {
        await add(oidc);
        await add(zrzur);
        const mira = new Browser();
        is('stranger: links', 401, (await mira.get('/extensions/signin/account')).status);
        is('stranger: link', 401, (await mira.post('/extensions/signin/account/link/oidc')).status);
        await mira.password('mira');
        is('two to link', 2, (await mira.get('/extensions/signin/account')).data.more.length);
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        await mira.state();
        is('twice', 'link_done', (await mira.post('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' })).data.problem);
        // The same outside account for a second person.
        const olaf = new Browser();
        await olaf.password('olaf');
        await olaf.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        is('belongs to somebody', 'link_taken', await message(olaf));
        // Another person signs in while the link is on its way.
        const left = await olaf.post('/extensions/signin/account/link/zrzur', { password: 'only-for-tests-1' });
        const back = (await fetch(left.data.url, { redirect: 'manual' })).headers.get('location');
        await olaf.post('/auth/logout');
        await olaf.password('mira');
        await olaf.get(back);
        is('linked to nobody', 0, (await rows("select l.id from signin_links l join signin_providers p on p.id = l.provider_id where p.kind = 'zrzur'")).length);
        const [link] = (await mira.get('/extensions/signin/account')).data.links;
        const theirs = new Browser();
        await theirs.password('olaf');
        is("somebody else's link", 404, (await theirs.post(`/extensions/signin/account/links/${link.id}`, { password: 'only-for-tests-1' }, 'DELETE')).status);
        is('unlink needs the password', 'need_password', (await mira.post(`/extensions/signin/account/links/${link.id}`, {}, 'DELETE')).data.problem);
        is('unlink', 204, (await mira.post(`/extensions/signin/account/links/${link.id}`, { password: 'only-for-tests-1' }, 'DELETE')).status);
        is('in the log', 1, (await log('signin:unlink')).length);
        await calm();
        const guesses = [];
        for (let i = 0; i < 6; i++) guesses.push((await mira.post('/extensions/signin/account/link/oidc', { password: 'x' })).data.problem);
        is('guessing the password stops', ['wrong_password', 'too_many'], [guesses[4], guesses[5]]);
        is('walk of the owner is not for others', 403, (await mira.post('/extensions/signin/test/oidc')).status);
    },
    async 'rights and wrong input of the owner page'() {
        const one = await add(oidc);
        const routes = [['GET', ''], ['PATCH', '/settings'], ['GET', '/next/oidc'], ['POST', '/providers'], ['PATCH', `/providers/${one.id}`], ['DELETE', `/providers/${one.id}`], ['POST', `/providers/${one.id}/check`], ['POST', '/try'], ['POST', `/try/${one.id}`], ['GET', `/providers/${one.id}/people`], ['DELETE', '/links/1']];
        const guest = new Browser();
        const mira = new Browser();
        await mira.password('mira');
        for (const [method, path] of routes) {
            const send = (browser) => (method === 'GET' ? browser.get(api + path) : browser.post(api + path, {}, method));
            is(`${method} ${path} as a stranger`, 401, (await send(guest)).status);
            is(`${method} ${path} as a person`, 403, (await send(mira)).status);
        }
        is('no secret comes back', false, (await admin.get(api)).text.includes('only-for-tests'));
        is('secret is encrypted', false, (await rows('select client_secret from signin_providers'))[0].client_secret.includes('only-for-tests'));
        const wrongs = {
            'unknown kind': { ...oidc, kind: 'x' }, 'foreign slug': { ...oidc, slug: '../x' }, 'taken slug': oidc, 'no label': { ...oidc, slug: 'oidc-3', label: '' }, 'long label': { ...oidc, slug: 'oidc-3', label: 'x'.repeat(41) }, 'label as a list': { ...oidc, slug: 'oidc-3', label: ['a'] }, 'address as a list': { ...oidc, slug: 'oidc-3', addresses: { issuer: [inside] } }, 'tags in the label': { ...oidc, slug: 'oidc-3', label: '<b>' },
            'no client': { ...oidc, slug: 'oidc-3', client_id: '' }, 'no issuer': { ...oidc, slug: 'oidc-3', addresses: {} }, 'http issuer': { ...oidc, slug: 'oidc-3', addresses: { issuer: 'http://id.example' } }, 'script as address': { ...plain, addresses: { ...plain.addresses, authorize: 'javascript:alert(1)' } },
            'no id field': { ...plain, fields: {} }, 'wrong field': { ...plain, fields: { id: 'a b' } }, 'wrong domain': { ...oidc, slug: 'oidc-3', rules: { domains: ['a b'] } }, 'wrong server': { ...zrzur, rules: { servers: ['x'] } }, 'wrong name rule': { ...oidc, slug: 'oidc-3', rules: { name: 'x' } }, 'text as switch': { ...oidc, slug: 'oidc-3', enabled: 'maybe' },
        };
        for (const [what, body] of Object.entries(wrongs)) is(what, 422, (await admin.post(`${api}/providers`, body)).status);
        is('kind cannot change', 422, (await change(one, { kind: 'zrzur' })).status);
        is('on without a secret', true, (await admin.post(`${api}/providers`, { kind: 'google', slug: 'google', label: 'Google', client_id: 'x', enabled: true })).status >= 400);
        is('nothing was made', 1, (await rows('select id from signin_providers')).length);
        is('unknown provider', 404, (await admin.post(`${api}/providers/9999`, { label: 'x' }, 'PATCH')).status);
        is('unknown kind for the redirect', true, (await admin.get(`${api}/next/x`)).status >= 400);
        is('settings', 422, (await admin.post(`${api}/options`, { above: 'x' }, 'PATCH')).status);
        is('settings: nothing', 422, (await admin.post(`${api}/options`, {}, 'PATCH')).status);
        for (const above of [true, false]) is(`the buttons above: ${above}`, [204, above], [(await admin.post(`${api}/options`, { above }, 'PATCH')).status, (await admin.get(api)).data.above]);
        await change(one, { label: 'New name', client_secret: '' });
        is('secret stays', true, (await rows('select client_secret from signin_providers'))[0].client_secret !== null);
        is('changes are in the log', true, (await log('signin:provider.update')).at(-1)?.properties.includes('label'));
        is('secret is not in the log', 0, (await rows("select id from activity_logs where properties like '%only-for-tests%'")).length);
        // The main way is one.
        const two = await add(oidc, { slug: 'oidc-2', main: true });
        await change(one, { main: true });
        const mains = await Promise.all([one.id, two.id].map(async (id) => Boolean((await rows('select main from signin_providers where id = ?', id))[0].main)));
        is('one main way', [true, false], mains);
        is('delete', true, (await admin.post(`${api}/providers/${two.id}`, undefined, 'DELETE')).status < 300);
    },
    async 'the redirect address is one and the same everywhere'() {
        for (const what of [oidc, zrzur, plain]) {
            const next = (await admin.get(`${api}/next/${what.kind}`)).data;
            const one = await add({ ...what, slug: next.slug });
            is('shown before and after saving', next.redirect, one.redirect);
            is('begins with the address of the panel', `${panel}/extensions/signin/back/${what.kind}`, one.redirect);
            const guest = new Browser();
            await guest.walk(`/extensions/signin/go/${what.kind}`);
            const { seen } = await control(undefined, 'GET');
            is('sent with the person', one.redirect, seen.authorize?.redirect_uri);
            is('sent with the code', one.redirect, seen.token?.redirect_uri);
            // Without anything in hand it still answers, and does not end in a "not found".
            is('answers there', [302, '/auth/login#signin'], await new Browser().get(one.redirect).then(({ status, to }) => [status, to]));
        }
    },
    async 'a check before anything is saved'() {
        const near = { ...plain, addresses: { ...plain.addresses, authorize: `${inside}/plain/authorize` } };
        const ask = async (what, id = '') => {
            const { status, data } = await admin.post(`${api}/try${id && `/${id}`}`, what);

            return status === 200 ? data.lines.map(({ tone, why }) => `${tone} ${why}`) : [status];
        };
        await control({ lie: 'near' });
        is('all right', ['good found_document', 'good found_keys', 'good found_client', 'good found_redirect'], await ask(oidc));
        is('plain, all right', ['good found_client', 'good found_redirect'], await ask(near));
        is('wrong secret', 'bad client_refused', (await ask({ ...oidc, client_secret: 'wrong' })).at(-1));
        is('wrong client', 'bad client_refused', (await ask({ ...near, client_id: 'nobody' })).at(-1));
        await control({ redirect: 'https://another.example/' });
        is('redirect not entered', 'bad door_refused', (await ask(oidc)).at(-1));
        is('plain, redirect not entered', 'bad door_refused', (await ask(near)).at(-1));
        await control({ redirect: null, lie: 'silent' });
        is('a page that says nothing', 'unsure redirect_later', (await ask(oidc)).at(-1));
        await control({ lie: '' });
        is('a page only people reach', 'unsure redirect_later', (await ask(oidc)).at(-1));
        is('one that says it only to people', ['good found_client', 'unsure redirect_later'], await ask(zrzur));
        is('nobody there', 'bad address_unknown|422', [...(await ask({ ...oidc, addresses: { issuer: 'https://nobody.invalid' } }))].map((one) => (one === 422 ? 'bad address_unknown|422' : one)).at(-1));
        is('nothing was saved', 0, (await rows('select id from signin_providers')).length);
        const one = await add(oidc);
        is('kept secret is used', 'good found_client', (await ask({ client_id: 'panel' }, one.id))[2]);
        is('kept secret goes to no new address', [422], await ask({ addresses: { issuer: `${inside}/elsewhere` } }, one.id));
        is('still as saved', 'panel', (await rows('select client_id from signin_providers'))[0].client_id);
    },
    async "the owner's own picture"() {
        const dot = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        const mark = `data:image/png;base64,${dot}`;
        const one = await add(oidc, { mark });
        is('an address, not the picture', true, /^\/extensions\/signin\/mark\/oidc\?[0-9a-f]{12}$/.test(one.mark));
        const got = await fetch(panel + one.mark);
        is('answered', [200, 'image/png', 'nosniff', dot], [got.status, got.headers.get('content-type'), got.headers.get('x-content-type-options'), Buffer.from(await got.arrayBuffer()).toString('base64')]);
        is('for everybody, and without a cookie', [true, null], [/public/.test(got.headers.get('cache-control')), got.headers.get('set-cookie')]);
        is('on the sign-in page', true, (await new Browser().get('/auth/login')).text.includes(one.mark.replaceAll('/', '\\/')) || (await new Browser().get('/auth/login')).text.includes(one.mark));
        is('only its name in the log', false, JSON.stringify(await log('signin:provider.create')).includes(dot));
        for (const [name, bad] of Object.entries({ svg: `data:image/svg+xml;base64,${Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>').toString('base64')}`, 'svg called png': `data:image/png;base64,${Buffer.from('<svg onload="alert(1)"/>').toString('base64')}`, address: 'https://evil.example/x.png', huge: `data:image/png;base64,${'A'.repeat(150000)}`, list: [mark] })) {
            is(name, 422, (await change(one, { mark: bad })).status);
        }
        is('stays with other changes', one.mark, (await change(one, { label: 'Our home' })).data.mark);
        is('taken away', null, (await change(one, { mark: null })).data.mark);
        is('and gone', 404, (await fetch(`${panel}/extensions/signin/mark/oidc`)).status);
        is('Zrzur keeps its own', null, (await add(zrzur, { mark })).mark);
    },
    async 'the check says what is wrong'() {
        const one = await add(oidc);
        const check = async () => (await admin.post(`${api}/providers/${one.id}/check`)).data.lines.map(({ tone, why }) => `${tone} ${why}`);
        is('all good', ['good found_document', 'good found_keys', 'good found_client', 'unsure redirect_later'], await check());
        const lies = { 'other-name': 'issuer_differs', 'not-json': 'not_json', moved: 'bad_status|not_json', huge: 'no_answer', 'no-keys': 'no_keys', inside: 'address_shape|address_private', script: 'address_shape' };
        for (const [lie, why] of Object.entries(lies)) {
            await control({ lie });
            const found = await check();
            is(`${lie} (${found})`, true, why.split('|').some((one) => found.at(-1) === `bad ${one}`));
        }
        await control({ lie: '' });
        await change(one, { client_secret: 'wrong' });
        is('wrong secret', 'bad client_refused', (await check()).at(-1));
        // The owner's own walk
        const walk = new Browser();
        await walk.password('olaf');
        await change(one, { client_secret: 'only-for-tests' });
        const back = await walk.walk('/extensions/signin/test/oidc');
        is('back on the owner page', '/panel/signin#signin', back.to?.replace(panel, ''));
        const { tested } = await walk.state();
        is('says who', ['ada-1', 'Ada Example'], [tested?.id, tested?.name]);
        is('nothing linked', 0, (await rows('select id from signin_links')).length);
        await control({ lie: 'signature' });
        await walk.walk('/extensions/signin/test/oidc');
        is('the owner reads the real reason', 'token_signature', await message(walk));
    },
    async 'no way out and not too often'() {
        await add(oidc, { rules: { create: true } });
        for (const redirect of ['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '/auth/login', ['/x'], '/a\nLocation: https://evil.example']) {
            await calm();
            await control({ person: { sub: 'loop', email: 'loop@example.test', username: 'loop' } });
            const browser = new Browser();
            is(`redirect ${JSON.stringify(redirect)}`, '/', (await browser.enter('oidc', { redirect })).to?.replace(panel, ''));
        }
        const browser = new Browser();
        is('another host name', 'wrong_host', (await new Browser(`http://127.0.0.1:${PANEL_PORT}`).post('/extensions/signin/go/oidc')).data?.problem);
        await browser.get('/sanctum/csrf-cookie');
        is('without the token against forged requests', 419, (await browser.ask('POST', '/extensions/signin/go/oidc', {}, { 'X-XSRF-TOKEN': 'x' })).status);
        await calm();
        const answers = [];
        for (let i = 0; i < 32; i++) answers.push((await browser.post('/extensions/signin/go/oidc')).status);
        is('thirty a minute', [200, 429], [answers[29], answers[30]]);
    },
    async 'an e-mail address links only after two proofs'() {
        const one = await add(oidc, { rules: { link_by_email: true } });
        const enter = async (more, slug = 'oidc') => {
            await calm();
            await control({ person: { verified: true, ...more } });
            const browser = new Browser();
            await browser.enter(slug);

            return browser;
        };
        const answer = (browser, body) => browser.post('/extensions/signin/person/code', body);
        const linked = async (name) => (await rows('select l.id from signin_links l join users u on u.id = l.user_id where u.username = ?', name)).length;
        // The trap: somebody gave their own account here the address of another person, and waits.
        await tool('run', { sql: "update users set email = 'victim@example.test' where username = 'mira'" });
        const victim = await enter({ sub: 'victim-1', name: 'Victim', email: 'victim@example.test' });
        is('the victim does not land in the prepared account', [null, 0], [await victim.who(), await linked('mira')]);
        const asked = (await victim.state()).person;
        is('asked for both proofs', [true, true, 'victim@example.test'], [asked?.link, asked?.needs, asked?.email]);
        const theirs = await letter('victim@example.test', 'Confirm');
        is('the code alone is not enough', ['need_password', null], [(await answer(victim, { code: theirs?.code })).data?.problem, await victim.who()]);
        is('nor with another password', ['wrong_password', null, 0], [(await answer(victim, { code: theirs?.code, password: 'my own' })).data?.problem, await victim.who(), await linked('mira')]);
        await tool('run', { sql: "update users set email = 'mira@example.test' where username = 'mira'" });
        is('the address changed on the way', ['link_by_hand', null], [(await answer(victim, { code: theirs?.code, password: 'only-for-tests-1' })).data?.problem, await victim.who()]);

        const mira = await enter({ sub: 'mira-1', name: 'Mira', email: 'mira@example.test' });
        is('password without the code', ['code_wrong', null], [(await answer(mira, { code: '000000', password: 'only-for-tests-1' })).data?.problem, await mira.who()]);
        const { code } = (await letter('mira@example.test', 'Confirm')) ?? {};
        is('both', true, (await answer(mira, { code, password: 'only-for-tests-1' })).data?.complete);
        is('in and linked', ['mira', 1], [await mira.who(), await linked('mira')]);
        is('in the log', 1, (await log('signin:link-email')).length);
        // The address is proven now: another provider links with one press, after saying what will be linked.
        await add(plain, { rules: { link_by_email: true } });
        let next = await enter({ sub: '77', name: 'Mira at the shop', email: 'mira@example.test' }, 'oauth');
        const said = (await next.state()).person;
        is('says what will be linked', [true, false, 'Mira at the shop', 'Shop'], [said?.link, said?.needs, said?.name, said?.provider]);
        is('nothing before the press', [null, 1], [await next.who(), await linked('mira')]);
        is('one press', [true, 'mira', 2], [(await answer(next, {})).data?.complete, await next.who(), await linked('mira')]);
        // Changed later: unproven again.
        await tool('run', { sql: "delete from signin_links where provider_id != ?", with: [one.id] });
        await tool('run', { sql: "update users set email = 'new@example.test' where username = 'mira'" });
        next = await enter({ sub: '78', name: 'New', email: 'new@example.test' }, 'oauth');
        is('a changed address is unproven', [null, true], [await next.who(), (await next.state()).person?.needs]);
        await tool('run', { sql: "update users set email = 'mira@example.test' where username = 'mira'" });
        // Whoever has rights over others is linked by hand only.
        await tool('run', { sql: 'delete from signin_links' });
        await tool('staff', { username: 'mira', on: true });
        next = await enter({ sub: 'mira-2', email: 'mira@example.test' });
        is('a staff role counts like an administrator', [null, 'link_by_hand'], [await next.who(), await message(next)]);
        await tool('staff', { username: 'mira', on: false });
    },
    async 'a waiting proof belongs to its own second step'() {
        await add(oidc, { rules: { link_by_email: true } });
        const linked = async () => (await rows('select l.id from signin_links l join users u on u.id = l.user_id where u.username = ?', 'theo')).length;
        const second = async (browser, token) => browser.post('/auth/login/checkpoint', { confirmation_token: token, authentication_code: await tool('totp') });
        let letters = 0;
        const wait = async () => {
            await calm();
            await tool('run', { sql: "update users set totp_authenticated_at = null where username = 'theo'" });
            await control({ person: { sub: 'stranger', name: 'Stranger', email: 'theo@example.test', verified: true } });
            const theo = new Browser();
            await theo.enter('oidc');
            const { code } = (await letter('theo@example.test', 'Confirm', ++letters)) ?? {};
            if (code) await theo.post('/extensions/signin/person/code', { code, password: 'only-for-tests-1' });

            return theo;
        };
        let theo = await wait();
        is('not linked before the second step', [null, 0], [await theo.who(), await linked()]);
        // Not finished; later they sign in as always, in the same browser.
        const later = await theo.password('theo');
        await second(theo, later.data?.data?.confirmation_token ?? later.data?.confirmation_token);
        is('another sign-in uses nothing up', ['theo', 0], [await theo.who(), await linked()]);
        theo = await wait();
        const { checkpoint } = await theo.state();
        await second(theo, checkpoint);
        is('its own second step links', ['theo', 1], [await theo.who(), await linked()]);
    },
    async 'what was unlinked or deleted stays so'() {
        const one = await add(oidc, { rules: { create: true } });
        const enter = async (more) => {
            await calm();
            await control({ person: { verified: true, ...more } });
            const browser = new Browser();
            await browser.enter('oidc');

            return browser;
        };
        const mira = new Browser();
        await mira.password('mira');
        await control({ person: { sub: 'mira-1', name: 'Mira', email: 'elsewhere@example.test' } });
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        const [link] = (await mira.get('/extensions/signin/account')).data.links;
        is('unlinked', 204, (await mira.post(`/extensions/signin/account/links/${link.id}`, { password: 'only-for-tests-1' }, 'DELETE')).status);
        let browser = await enter({ sub: 'mira-1', email: 'elsewhere@example.test' });
        is('no way back by itself', [null, 'unlinked'], [await browser.who(), await message(browser)]);
        await control({ person: { sub: 'mira-1', name: 'Mira', email: 'elsewhere@example.test' } });
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        is('by hand', 'linked', await message(mira));
        browser = await enter({ sub: 'mira-1' });
        is('works again', 'mira', await browser.who());
        // After a new password they are offered to unlink everything.
        is('nothing to offer', false, (await mira.get('/extensions/signin/account')).data.changed);
        await mira.post('/api/client/account/password', { current_password: 'only-for-tests-1', password: 'only-for-tests-2', password_confirmation: 'only-for-tests-2' }, 'PUT');
        is('offered after a new password', true, (await mira.get('/extensions/signin/account')).data.changed);
        is('needs the password', 403, (await mira.post('/extensions/signin/account/links', {}, 'DELETE')).status);
        is('unlink all', [204, 0], [(await mira.post('/extensions/signin/account/links', { password: 'only-for-tests-2' }, 'DELETE')).status, (await rows('select id from signin_links')).length]);
        // Deleted by the owner
        browser = await enter({ sub: 'pest', name: 'Pest', username: 'pest', email: 'pest@example.test' });
        is('made', 'pest', await browser.who());
        const [{ id }] = await rows("select id from users where username = 'pest'");
        await admin.post(`/api/application/users/${id}`, undefined, 'DELETE');
        browser = await enter({ sub: 'pest', name: 'Pest', username: 'pest', email: 'other@example.test' });
        is('no new account for a deleted one', [null, 'gone'], [await browser.who(), await message(browser)]);
        const gone = (await admin.get(`${api}/providers/${one.id}/gone`)).data?.gone ?? [];
        is('the owner sees both', ['deleted Pest', 'unlinked Mira'], gone.map(({ why, name }) => `${why} ${name}`).sort());
        is('released', 204, (await admin.post(`${api}/gone/${gone.find(({ why }) => why === 'deleted')?.id}`, {}, 'DELETE')).status);
        browser = await enter({ sub: 'pest', name: 'Pest', username: 'pest', email: 'other@example.test' });
        is('may join again', 'pest', await browser.who());
        // Deleted while another browser waits for a code: the code makes no new account.
        await rows("select id from users where username = 'pest'").then(([one]) => admin.post(`/api/application/users/${one.id}`, undefined, 'DELETE'));
        await control({ person: { sub: 'slow-1', name: 'Slow', username: 'slow', email: null } });
        const [first, second] = [new Browser(), new Browser()];
        await calm(); // Once: it forgets the codes as well.
        for (const [each, email] of [[first, 'slow@example.test'], [second, 'slow2@example.test']]) {
            await each.enter('oidc');
            await each.post('/extensions/signin/person/email', { email });
        }
        const join = async (each, email) => (await each.post('/extensions/signin/person/code', { code: (await letter(email, 'code'))?.code })).data;
        is('the first browser is in', true, (await join(first, 'slow@example.test')).complete);
        const [slow] = await rows("select id from users where username = 'slow'");
        await admin.post(`/api/application/users/${slow.id}`, undefined, 'DELETE');
        is('the second one is told', 'gone', (await join(second, 'slow2@example.test')).problem);
        is('and made nobody', [0, null], [(await rows("select id from users where email = 'slow2@example.test'")).length, await second.who()]);
    },
    async 'names, and many at once'() {
        const one = await add(oidc, { rules: { create: true } });
        const enter = async (more, browser = new Browser()) => {
            await control({ person: { verified: true, ...more } });
            await browser.enter('oidc');

            return browser.who();
        };
        for (const [index, username] of ['root', 'Admin', 'admin-2', 'adm1n', 'the_administrator', 'Support', 'pterodactyl', 'مدير', 'администратор', '管理员', 'administrateur'].entries()) {
            await calm();
            is(`reserved: ${username}`, true, /^user-[a-z0-9]{8}$/.test(await enter({ sub: `r${index}`, username, name: 'Somebody', email: `r${index}@example.test` })));
        }
        await calm();
        is('a name that only begins like one', 'rootbeer', await enter({ sub: 'beer', username: 'rootbeer', email: 'beer@example.test' }));
        // The same new person from six windows
        await calm();
        await control({ person: { sub: 'six', username: 'six', name: 'Six', email: 'six@example.test', verified: true } });
        const windows = await Promise.all(Array.from({ length: 6 }, async () => {
            const browser = new Browser();
            await browser.enter('oidc');

            return (await browser.who()) ?? (await message(browser));
        }));
        is('one account, everybody in', [Array(6).fill('six'), 1], [windows, (await rows("select id from users where email = 'six@example.test'")).length]);
        // Twenty guesses in the same moment
        await calm();
        await change(one, { rules: { create: true } });
        await control({ person: { sub: 'guess', username: 'guess', name: 'Guess', email: 'guess@example.test', verified: false } });
        const guess = new Browser();
        await guess.enter('oidc');
        await guess.state();
        await guess.post('/extensions/signin/person/email', { email: 'guess@example.test' });
        const answers = await Promise.all(Array.from({ length: 12 }, (_, i) => guess.post('/extensions/signin/person/code', { code: String(800000 + i) })));
        is('five guesses, however fast', true, answers.filter(({ data }) => data?.problem === 'code_wrong').length <= 5);
        // Ten new accounts an hour from one place
        await calm();
        const made = [];
        for (let i = 0; i < 12; i++) {
            made.push(Boolean(await enter({ sub: `ten${i}`, username: `ten${i}`, email: `ten${i}@example.test` })));
        }
        is('ten an hour', 10, made.filter(Boolean).length);
    },
    async 'the owner cannot store what does not fit'() {
        const next = (await admin.get(`${api}/next/oidc`)).data;
        const first = await admin.post(`${api}/providers`, { ...oidc, ...next, enabled: false });
        const again = await admin.post(`${api}/providers`, { ...oidc, slug: next.slug, draft: next.draft, label: 'Our house!', enabled: false });
        is('two presses, one provider', [first.data?.id, 1, 'Our house!'], [again.data?.id, (await rows('select id from signin_providers')).length, again.data?.label]);
        const field = ({ status, data }) => [status, data?.errors?.[0]?.meta?.source_field, data?.errors?.[0]?.detail];
        is('the same name twice', [422, 'label', 'wrong.taken'], field(await admin.post(`${api}/providers`, { ...oidc, slug: 'oidc-7', label: 'our house!' })));
        for (const issuer of ['https://127.0.0.1', 'https://[::1]', 'https://10.0.0.4:8443/realms/a', 'https://localhost']) is(`private: ${issuer}`, [422, 'addresses.issuer', 'wrong.private'], field(await admin.post(`${api}/providers`, { ...oidc, slug: 'oidc-8', label: 'P', addresses: { issuer } })));
        is('http', [422, 'addresses.issuer', 'wrong.address'], field(await admin.post(`${api}/providers`, { ...oidc, slug: 'oidc-8', label: 'P', addresses: { issuer: 'http://id.example' } })));
        is('nobody there', [422, 'addresses.issuer', 'wrong.unknown'], field(await admin.post(`${api}/providers`, { ...oidc, slug: 'oidc-8', label: 'P', addresses: { issuer: 'https://nobody.invalid' } })));
        const shop = await add(plain);
        is('another address needs the secret again', [422, 'client_secret', 'wrong.secret'], field(await change(shop, { addresses: { ...plain.addresses, token: `${inside}/plain/other` } })));
        is('with it', 200, (await change(shop, { addresses: { ...plain.addresses, token: `${inside}/plain/other` }, client_secret: 'only-for-tests' })).status);
        is('the same addresses do not', 200, (await change(shop, { addresses: { ...plain.addresses, token: `${inside}/plain/other` } })).status);
    },
    async 'rules are looked at again at every sign-in'() {
        const one = await add(oidc, { rules: { create: true, domains: ['house.test'] } });
        const enter = async (more = {}, slug = 'oidc') => {
            await calm();
            await control({ person: { sub: 'ada-1', name: 'Ada', username: 'ada', email: 'ada@house.test', verified: true, ...more } });
            const browser = new Browser();
            await browser.enter(slug);

            return [await browser.who(), await message(browser)];
        };
        is('in', ['ada', null], await enter());
        is('left the house', [null, 'domain_missing'], await enter({ email: 'ada@elsewhere.test' }));
        is('nothing said about it', ['ada', null], await enter({ email: null }));
        await change(one, { rules: { again: false } });
        is('switched off', ['ada', null], await enter({ email: 'ada@elsewhere.test' }));
        const z = await add(zrzur, { rules: { create: true, servers: ['01ARZ3NDEKTSV4RRFFQ69G5FAV'] } });
        await tool('run', { sql: 'delete from signin_links' });
        const mira = new Browser();
        await mira.password('mira');
        const person = { sub: '01ARZ3NDEKTSV4RRFFQ69G5FAA', name: 'Nour', username: 'nour', servers: ['01ARZ3NDEKTSV4RRFFQ69G5FAV'] };
        await control({ person });
        await mira.walk('/extensions/signin/account/link/zrzur', { password: 'only-for-tests-1' });
        is('on the server', ['mira', null], await enter(person, 'zrzur'));
        is('left the server', [null, 'server_missing'], await enter({ ...person, servers: [] }, 'zrzur'));
        await change(z, { rules: { create: false } });
        is('also when no accounts are made', [null, 'server_missing'], await enter({ ...person, servers: [] }, 'zrzur'));
        // A new link is a new way in: the lists count for it, also when they are not looked at at every sign-in.
        const link = async (slug, who) => {
            await calm();
            await tool('run', { sql: 'delete from signin_links' });
            await control({ person: who });
            await mira.walk(`/extensions/signin/account/link/${slug}`, { password: 'only-for-tests-1' });

            return [await message(mira), (await rows('select id from signin_links')).length];
        };
        const ada = { sub: 'ada-9', name: 'Ada', username: 'ada', email: 'ada@house.test', verified: true };
        for (const again of [true, false]) {
            await change(one, { rules: { again } });
            await change(z, { rules: { again } });
            is(`link, right domain, ${again}`, ['linked', 1], await link('oidc', ada));
            is(`link, other domain, ${again}`, ['domain_missing', 0], await link('oidc', { ...ada, email: 'ada@elsewhere.test' }));
            is(`link, address not confirmed there, ${again}`, ['domain_missing', 0], await link('oidc', { ...ada, verified: false }));
            is(`link, no address, ${again}`, ['domain_missing', 0], await link('oidc', { ...ada, email: null }));
            is(`link, on the server, ${again}`, ['linked', 1], await link('zrzur', person));
            is(`link, not on the server, ${again}`, ['server_missing', 0], await link('zrzur', { ...person, servers: [] }));
        }
    },
    async 'a fault of ours stops nothing of the panel'() {
        await add(oidc);
        const mira = new Browser();
        await mira.password('mira');
        await mira.walk('/extensions/signin/account/link/oidc', { password: 'only-for-tests-1' });
        is('an older install is completed, links stay', [true, true, true, 1, 1], await tool('complete'));
        for (const table of ['signin_proven', 'signin_gone', 'signin_accounts', 'signin_links', 'signin_providers']) {
            const name = `kim${table.length}${Date.now() % 100000}`;
            const made = await admin.post('/api/admin/users', { email: `${name}@example.test`, username: name, name_first: 'Kim', name_last: 'Example', root_admin: false, password: 'only-for-tests-1' });
            const [user] = await rows('select id, uuid from users where username = ?', name);
            if (!user) throw new Error(`Nobody was made: ${made.status} ${made.text.slice(0, 200)}`);
            await tool('away', { table, on: true });
            try {
                is(`the sign-in page without ${table}`, 200, (await new Browser().get('/auth/login')).status);
                const kim = new Browser();
                await kim.password(name);
                is(`a password without ${table}`, name, await kim.who());
                const gone = await admin.post(`/api/admin/users/${user.id}`, undefined, 'DELETE');
                is(`somebody deleted without ${table} (${gone.status})`, 0, (await rows('select id from users where id = ?', user.id)).length);
                is('and the panel says so', true, gone.status < 300);
            } finally {
                await tool('away', { table, on: false });
            }
        }
    },
    async 'found tables start switched off'() {
        await add(oidc);
        await tool('forgotten');
        const guest = new Browser();
        is('no way in', 404, (await guest.post('/extensions/signin/go/oidc')).status);
        const seen = (await admin.get(api)).data;
        is('the owner is asked', [true, false], [seen.found, seen.providers[0]?.enabled]);
        is('kept', 204, (await admin.post(`${api}/found`, { keep: true })).status);
        const kept = (await admin.get(api)).data;
        is('still off', [false, 1, false], [kept.found, kept.providers.length, kept.providers[0]?.enabled]);
        await tool('forgotten');
        await admin.get(api);
        await admin.post(`${api}/found`, { keep: false });
        is('or thrown away', [false, 0], await admin.get(api).then(({ data }) => [data.found, data.providers.length]));
    },
    async 'Microsoft: many organisations behind one address'() {
        const mine = '11111111-2222-4333-8444-555555555555';
        const other = '22222222-2222-4333-8444-555555555555';
        const personal = '9188040d-6c67-4c5b-b112-36a304b66dad';
        const ada = { sub: 'ada-1', oid: '00000000-0000-4000-8000-0000000000a1', tid: mine };
        const one = await pretend('microsoft', { login: `${inside}/ms` });
        is('linked', 'linked', await message(await linkMira('microsoft')));
        const again = await enterAs('microsoft', ada);
        const sent = new URL(again.last.sent);
        is('comes in', 'mira', await again.who());
        is('asked for', ['/ms/common/oauth2/v2.0/authorize', 'openid profile', 'S256'], [sent.pathname, sent.searchParams.get('scope'), sent.searchParams.get('code_challenge_method')]);
        // Organisation and number together are the person. "sub" is another one for every registration at Microsoft.
        is('same number in another organisation', null, await (await enterAs('microsoft', { ...ada, tid: other })).who());
        is('somebody else in the same one', null, await (await enterAs('microsoft', { ...ada, oid: '00000000-0000-4000-8000-0000000000b2' })).who());
        is('another sub is the same person', 'mira', await (await enterAs('microsoft', { ...ada, sub: 'x' })).who());
        await enterAs('microsoft', ada);
        await lies(one, {
            'ms-issuer': 'token_issuer', 'ms-no-tid': 'token_issuer', 'ms-tid': 'token_issuer', 'ms-no-oid': 'no_id', 'ms-other-key': 'token_key', 'ms-key-nobody': 'token_key', signature: 'token_signature',
            audience: 'token_audience', old: 'token_time', nonce: 'token_nonce', iss: 'token_issuer', 'token-html': 'not_json', 'token-huge': 'no_answer', 'token-silent': 'no_answer',
        });

        // An address at Microsoft is whatever the administrator of an organisation there typed ("nOAuth"). Nobody gets an account by it.
        const thief = { sub: 'thief', oid: '00000000-0000-4000-8000-0000000000ee', tid: other, email: 'mira@example.test', verified: true };
        await change(one, { rules: { link_by_email: true, create: false } });
        const first = await enterAs('microsoft', thief);
        is('the address of mira opens nothing', [null, 'unknown_person'], [await first.who(), await message(first)]);
        await change(one, { rules: { link_by_email: true, create: true } });
        const second = await enterAs('microsoft', thief);
        const { person } = await second.state();
        is('it only stands in the box', [null, false, 'mira@example.test', false], [await second.who(), person.link, person.email, person.sent]);
        is('nothing is told about it', 200, (await second.post('/extensions/signin/person/email', { email: 'mira@example.test' })).status);
        is('mira gets a letter without a code', null, (await letter('mira@example.test', 'already have an account')).code);
        is('a guess is wrong', 'code_wrong', (await second.post('/extensions/signin/person/code', { code: '123456' })).data.problem);
        is('one link as before', 1, (await rows('select id from signin_links')).length);
        const sami = await enterAs('microsoft', { sub: 'sami', oid: '00000000-0000-4000-8000-0000000000c3', email: 'sami@house.test', name: 'Sami Haddad' });
        await sami.post('/extensions/signin/person/email', { email: 'sami@house.test' });
        const { code } = await letter('sami@house.test', 'Your code');
        is('a new person confirms the address', [200, true], await sami.post('/extensions/signin/person/code', { code }).then(({ status, data }) => [status, data.complete]));
        // The list of domains counts for the address somebody confirmed, never for the one Microsoft names.
        await change(one, { rules: { link_by_email: false, create: true, domains: ['firm.test'] } });
        const liar = await enterAs('microsoft', { sub: 'liar', oid: '00000000-0000-4000-8000-0000000000d4', email: 'boss@firm.test' });
        is('another address than the named one', 'domain_missing', (await liar.post('/extensions/signin/person/email', { email: 'liar@example.test' })).data.problem);

        // Which accounts may come
        const only = async (tenant, more) => {
            is(`${tenant} is stored`, 200, (await change(one, { fields: { tenant } })).status);
            const browser = await enterAs('microsoft', { ...ada, ...more });

            return [await browser.who(), await message(browser)];
        };
        is('this organisation', ['mira', null], await only(mine, {}));
        is('this organisation by its domain', ['mira', null], await only('house.test', {}));
        is('any organisation', ['mira', null], await only('organizations', {}));
        is('another organisation', [null, 'provider_failed'], await only(mine, { tid: other }));
        is('a personal account where one organisation may', [null, 'provider_failed'], await only(mine, { tid: personal }));
        is('a personal account where organisations may', [null, 'provider_failed'], await only('organizations', { tid: personal }));
        is('an organisation where personal accounts may', [null, 'provider_failed'], await only('consumers', {}));
        is('stored in small letters', 'house.test', (await change(one, { fields: { tenant: 'House.Test' } })).data.fields.tenant);
        for (const tenant of ['common/../x', 'x', 'https://house.test', '..']) is(`tenant ${tenant}`, 422, (await change(one, { fields: { tenant } })).status);
        await change(one, { fields: { tenant: 'consumers' } });
        await tool('run', { sql: 'delete from signin_links' });
        await control({ person: { tid: personal } });
        is('a personal account signs with its own key', 'linked', await message(await linkMira('microsoft')));

        const lines = await checked(one);
        is('check', [true, false], [lines.includes('good found_document'), lines.some((line) => line.startsWith('bad'))]);
        await calm();
        await control({ lie: 'ms-document' });
        is('check of a wrong description', true, (await checked(one)).includes('bad issuer_differs'));
        await control({ lie: '' });
        const form = await add({ kind: 'microsoft', slug: 'microsoft-2', label: 'Second', client_id: 'x', client_secret: 'x', enabled: false, addresses: { login: 'https://evil.example', issuer: 'https://evil.example' }, fields: { tenant: 'house.test', id: 'x' } });
        is('only the tenant is a field', { tenant: 'house.test' }, form.fields);
        is('no address through the form', 0, Object.keys(form.addresses).length);
        is('needs a secret', 'need_secret', (await admin.post(`${api}/providers`, { kind: 'microsoft', slug: 'microsoft-3', label: 'Third', client_id: 'x', enabled: true })).data.problem);
    },
    async "GitLab, also of one's own"() {
        const form = (more) => admin.post(`${api}/providers`, { kind: 'gitlab', slug: 'gitlab', label: 'GitLab', client_id: 'panel', client_secret: 'only-for-tests', enabled: true, ...more });
        for (const [address, want] of [['http://127.0.0.1:9000', 'wrong.private'], ['http://169.254.169.254/latest', 'wrong.private'], ['http://cache:6379', 'wrong.private'], ['ftp://gitlab.example.com', 'wrong.address'], ['javascript:alert(1)', 'wrong.address']]) {
            const { status, data } = await form({ addresses: { issuer: address } });
            is(`address ${address}`, [422, true], [status, [want, 'wrong.address'].includes(data.errors?.[0]?.detail)]);
        }
        const bare = await form({ enabled: false });
        is('without an address it is gitlab.com', [201, 0], [bare.status, Object.keys(bare.data.addresses).length]);
        await admin.post(`${api}/providers/${bare.data.id}`, undefined, 'DELETE');
        const one = (await form({ addresses: { issuer: `${inside}/gitlab/` } })).data;
        await linkMira('gitlab');
        const again = await enterAs('gitlab');
        const sent = new URL(again.last.sent).searchParams;
        is('comes in', ['mira', 'openid profile', 'S256'], [await again.who(), sent.get('scope'), sent.get('code_challenge_method')]);
        await lies(one, {
            issuer: 'token_issuer', audience: 'token_audience', party: 'token_audience', old: 'token_time', nonce: 'token_nonce', 'no-nonce': 'token_nonce', signature: 'token_signature', changed: 'token_signature', 'no-sub': 'no_id',
            none: 'token_shape', hs: 'token_algorithm', 'unknown-key': 'token_key', iss: 'token_issuer', 'no-id-token': 'no_id_token', 'token-huge': 'no_answer', 'token-silent': 'no_answer',
        });
        is('people hang on the address', 'basis_in_use', (await change(one, { addresses: { issuer: inside }, client_secret: 'only-for-tests' })).data.problem);
        is('another address needs the secret again', 422, (await change(one, { addresses: {} })).status);
        await change(one, { rules: { link_by_email: true, create: false } });
        await tool('run', { sql: 'delete from signin_links' });
        const unsure = await enterAs('gitlab', { email: 'mira@example.test', verified: false });
        is('an address that is not verified', [null, 'unknown_person'], [await unsure.who(), await message(unsure)]);
        const known = await enterAs('gitlab', { verified: true });
        is('a verified one asks for both proofs', [null, true, true], await known.state().then(async ({ person }) => [await known.who(), person?.link, person?.needs]));
        await calm();
        await control({ lie: 'other-name' });
        is('check: calls itself something else', true, (await checked(one)).includes('bad issuer_differs'));
        await control({ lie: '' });
    },
    async "one's own address is switched off again"() {
        // The page sends no addresses at all then. That is another provider, so it needs the secret, and nobody may be linked.
        for (const [what, own] of [[zrzur, zrzur.addresses], [{ kind: 'gitlab', slug: 'gitlab', label: 'GitLab', client_id: 'panel', client_secret: 'only-for-tests', enabled: true }, { issuer: `${inside}/gitlab` }]]) {
            const one = await add(what, { addresses: own });
            is(`${what.kind} without the secret`, 422, (await change(one, { addresses: {} })).status);
            const { status, data } = await change(one, { addresses: {}, client_secret: 'only-for-tests' });
            is(`${what.kind} is the common one again`, [200, {}], [status, data.addresses]);
        }
        const kept = await add(oidc);
        await change(kept, { addresses: {}, client_secret: 'only-for-tests' });
        is('where one is needed it stays', { issuer: inside }, (await admin.get(api)).data.providers.find(({ id }) => id === kept.id).addresses);
        const google = await add({ kind: 'google', slug: 'google', label: 'Google', client_id: 'x', client_secret: 'x', enabled: false, addresses: { issuer: 'https://evil.example', login: 'https://evil.example', home: 'x' }, fields: { id: 'x', scopes: 'x' } });
        is('nothing unknown is stored', [{}, {}], [google.addresses, google.fields]);
    },
    async 'Twitch says only what it is asked'() {
        const one = await pretend('twitch', { issuer: `${inside}/twitch/oauth2` });
        await linkMira('twitch');
        const again = await enterAs('twitch');
        const sent = new URL(again.last.sent).searchParams;
        is('comes in', 'mira', await again.who());
        is('asked for', ['openid', '{"id_token":{"preferred_username":null}}', 'S256'], [sent.get('scope'), sent.get('claims'), sent.get('code_challenge_method')]);
        is('the name is known', 'Ada Example', (await rows('select name from signin_links'))[0].name);
        await lies(one, { issuer: 'token_issuer', audience: 'token_audience', old: 'token_time', nonce: 'token_nonce', signature: 'token_signature', 'no-sub': 'no_id', 'no-id-token': 'no_id_token', iss: 'token_issuer', 'token-huge': 'no_answer', 'token-silent': 'no_answer', 'token-html': 'not_json' });
        await change(one, { rules: { link_by_email: true, create: true } });
        await tool('run', { sql: 'delete from signin_links' });
        const known = await enterAs('twitch', { email: 'mira@example.test', verified: true });
        is('now with the address', 'openid user:read:email', new URL(known.last.sent).searchParams.get('scope'));
        is('a verified one asks for both proofs', [null, true, true], await known.state().then(async ({ person }) => [await known.who(), person?.link, person?.needs]));
        await control({ lie: 'twitch-unverified' });
        const said = await enterAs('twitch', { verified: false });
        is('one that is not verified links nothing', [null, false], await said.state().then(async ({ person }) => [await said.who(), person?.link]));
        await control({ lie: '' });
        is('check', false, (await checked(one)).some((line) => line.startsWith('bad')));
        await change(one, { client_secret: 'wrong' });
        await calm();
        is('check with a wrong secret', false, (await checked(one)).includes('good found_client'));
    },
    async 'Steam gives a number and nothing else'() {
        const one = await pretend('steam', { home: `${inside}/steam` });
        const mira = await linkMira('steam');
        is('linked', 'linked', await message(mira));
        const sent = new URL(mira.last.sent).searchParams;
        is('asked for', ['checkid_setup', `${panel}/`, true], [sent.get('openid.mode'), sent.get('openid.realm'), sent.get('openid.return_to').startsWith(`${panel}/extensions/signin/back/steam?state=`)]);
        is('Steam was asked once', 1, (await control()).seen.steam);
        const again = await enterAs('steam');
        is('comes in', 'mira', await again.who());
        const wrongOne = await enterAs('steam', { steam: '76561197960287931' });
        is('another number', [null, 'unknown_person'], [await wrongOne.who(), await message(wrongOne)]);
        await control({ person: { steam: '76561197960287930' } });

        // The same answer once more: in the same browser, in another one, and under a new question.
        await again.post('/auth/logout');
        await again.get(again.last.back);
        is('again', [null, 'expired'], [await again.who(), await message(again)]);
        const thief = new Browser();
        await thief.get(again.last.back);
        is('in another browser', [null, 'expired'], [await thief.who(), await message(thief)]);
        const left = await thief.post('/extensions/signin/go/steam');
        const old = new URL(again.last.back);
        old.searchParams.set('state', new URL(new URL(left.data.url).searchParams.get('openid.return_to')).searchParams.get('state'));
        await thief.get(String(old));
        is('under a new question', [null, 'steam_field'], [await thief.who(), await lastProblem(one)]);
        await lies(one, {
            'steam-endpoint': 'steam_field', 'steam-return': 'steam_field', 'steam-identity': 'steam_field', 'steam-unsigned': 'steam_field', 'steam-missing': 'steam_field', 'steam-no-nonce': 'steam_field', 'steam-group': 'steam_field',
            'steam-letters': 'steam_field', 'steam-twice': 'steam_field', 'steam-old': 'steam_old', 'steam-future': 'steam_old', 'steam-changed': 'steam_refused', 'steam-refuse': 'steam_refused', 'steam-almost': 'steam_refused',
            'steam-both': 'steam_refused', 'steam-html': 'steam_refused', 'steam-error': 'bad_status', 'steam-huge': 'no_answer', 'steam-silent': 'no_answer', error: 'sent_back',
        });
        await control({ lie: 'steam-http' });
        is('with http, as one of its pages writes', 'mira', await (await enterAs('steam')).who());
        await control({ lie: 'denied' });
        is('not allowed there', 'denied', await message(await enterAs('steam')));
        await control({ lie: '' });

        // Whatever the rules say: nobody is found by an address, and a new account needs one that was confirmed here.
        await change(one, { rules: { link_by_email: true, create: true, domains: ['house.test'] } });
        is('whoever is linked stays in', 'mira', await (await enterAs('steam')).who());
        const fresh = await enterAs('steam', { steam: '76561197960287999' });
        is('a new person is asked', [null, '', false, false], await fresh.state().then(async ({ person }) => [await fresh.who(), person?.email, person?.sent, person?.link]));
        is('other domain', 'domain_missing', (await fresh.post('/extensions/signin/person/email', { email: 'kim@example.test' })).data.problem);
        await fresh.post('/extensions/signin/person/email', { email: 'kim@house.test' });
        await fresh.post('/extensions/signin/person/code', { code: (await letter('kim@house.test', 'Your code')).code });
        is('neutral name', true, /^user-[a-z0-9]{8}$/.test(await fresh.who()));
        is('no made-up address', ['kim@house.test'], (await rows("select email from users where username like 'user-%'")).map(({ email }) => email));

        is('check', ['good found_steam'], await checked(one));
        await control({ lie: 'steam-moved' });
        is('check when it moved', ['bad steam_changed'], await checked(one));
        await control({ lie: '' });
        const made = await add({ kind: 'steam', slug: 'steam-2', label: 'Second', client_id: 'x', client_secret: 'x', enabled: true, addresses: { home: 'https://evil.example' } });
        is('nothing of that through the form', ['', false, 0], [made.client_id, made.has_secret, Object.keys(made.addresses).length]);
    },
    async 'passkeys'() {
        const mira = new Browser();
        await mira.password('mira');
        const guest = new Browser();
        const own = '/extensions/signin/account/passkeys';
        const word = { password: 'only-for-tests-1' };
        is('off at first', [404, 404, false], [(await guest.post('/extensions/signin/passkey/ask')).status, (await mira.post(`${own}/ask`, word)).status, (await admin.get(api)).data.passkeys.on]);
        is('others cannot switch them on', [403, 403, 403], [(await mira.post(`${api}/options`, { passkeys: true }, 'PATCH')).status, (await mira.get(`${api}/passkeys`)).status, (await mira.post(`${api}/passkeys/1`, {}, 'DELETE')).status]);
        is('the owner can', [204, true], [(await admin.post(`${api}/options`, { passkeys: true }, 'PATCH')).status, (await admin.get(api)).data.passkeys.on]);
        is('that is all it changes', false, (await admin.get(api)).data.above);
        is('strangers make none', [401, 401], [(await guest.post(`${own}/ask`)).status, (await guest.post(own)).status]);
        is('needs the password', ['need_password', 'wrong_password'], [(await mira.post(`${own}/ask`)).data.problem, (await mira.post(`${own}/ask`, { password: 'x' })).data.problem]);
        const { data: asked } = await mira.post(`${own}/ask`, word);
        is('what the browser is asked', [PANEL_HOST, 'mira', [-8, -7, -257], 'required', 'required', 'none', []], [asked.rp.id, asked.user.name, asked.pubKeyCredParams.map(({ alg }) => alg), asked.authenticatorSelection.userVerification, asked.authenticatorSelection.residentKey, asked.attestation, asked.excludeCredentials]);
        const key = new Device();
        const made = key.make(asked);
        is('made', 201, (await mira.post(own, { ...made, name: 'My <b>key</b>' })).status);
        is('the same answer again', 'passkey_old', (await mira.post(own, { ...made, name: 'x' })).data.problem);
        const { mine } = (await mira.get('/extensions/signin/account')).data.passkeys;
        is('in the list, without its key', [1, ['id', 'name', 'copied', 'works', 'since', 'used'], null], [mine.length, Object.keys(mine[0]), mine[0].used]);
        is('a letter says so', true, Boolean(await letter('mira@example.test', 'passkey')));
        is('in the log', 1, (await log('signin:passkey.create')).length);

        await calm();
        const enter = async (lie = {}, more = {}, device = key) => {
            await calm();
            const browser = new Browser();
            const { data } = await browser.post('/extensions/signin/passkey/ask', { redirect: '/account' });
            const answer = await browser.post('/extensions/signin/passkey/enter', { ...device.use(data, lie), ...more });

            return [await browser.who(), answer.data?.problem ?? answer.data?.path ?? answer.status, browser];
        };
        const [who, path, browser] = await enter();
        is('signs in', ['mira', '/account'], [who, path]);
        is('in the log and in the list', [1, true], [(await log('signin:passkey.login')).length, (await browser.get('/extensions/signin/account')).data.passkeys.mine[0].used !== null]);
        is('counted as just proved', true, (await browser.get('/extensions/signin/account')).data.fresh);
        is('already in', 'already_in', (await browser.post('/extensions/signin/passkey/ask')).data.problem);
        for (const redirect of ['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', ['x']]) {
            const one = new Browser();
            const { data } = await one.post('/extensions/signin/passkey/ask', { redirect });
            is(`does not lead to ${redirect}`, '/', (await one.post('/extensions/signin/passkey/enter', key.use(data))).data?.path);
            await calm();
        }

        // Everything a wrong answer can be wrong in. The counter of the real device stays where it is.
        const stranger = new Device();
        stranger.id = key.id;
        stranger.handle = key.handle;
        const before = (await rows('select sign_count from signin_passkeys'))[0].sign_count;
        const refused = {
            'another key': [{}, {}, stranger], 'another page': [{ origin: 'https://evil.example' }], 'another port': [{ origin: `http://${PANEL_HOST}:1` }], 'another panel': [{ rp: 'evil.example' }],
            'inside another page': [{ client: { crossOrigin: true } }], 'an answer for making one': [{ type: 'webauthn.create' }], 'nobody there': [{ flags: 0x04 }], 'nobody recognised': [{ flags: 0x01 }],
            'copied though it cannot be': [{ flags: 0x15 }], 'now it may be copied': [{ flags: 0x0d }], 'another question': [{ challenge: randomBytes(32).toString('base64url') }], 'somebody else': [{}, { person: randomBytes(32).toString('base64url') }],
            'the counter stands still': [{ count: before }], 'the counter goes back': [{ count: 1 }], 'the counter is gone': [{ count: 0 }], 'changed afterwards': [{ late: true }],
        };
        for (const [what, how] of Object.entries(refused)) is(what, [null, 'passkey_failed'], (await enter(...how)).slice(0, 2));
        is('refusals are in the log', Object.keys(refused).length, (await log('signin:passkey.refused')).length);
        is('the counter did not move', before, (await rows('select sign_count from signin_passkeys'))[0].sign_count);
        is('unknown passkey', [null, 'passkey_unknown'], (await enter({}, {}, Object.assign(new Device(), { handle: key.handle }))).slice(0, 2));
        for (const [name, value] of [['id', ''], ['id', ['x']], ['id', null], ['client', 'x x'], ['client', 'eA'], ['device', 'eA'], ['device', 'A'.repeat(30000)], ['signature', 'eA'], ['person', '']]) {
            const [nobody, problem] = await enter({}, { [name]: value });
            is(`${name}: ${String(value).slice(0, 9)}`, [null, 'passkey_failed'], [nobody, problem]);
        }

        // Each question once, in the browser that asked it, and only the newest.
        await calm();
        const one = new Browser();
        const two = new Browser();
        const { data: first } = await one.post('/extensions/signin/passkey/ask');
        const { data: second } = await one.post('/extensions/signin/passkey/ask');
        const answer = key.use(second);
        is('in another browser', 'passkey_old', (await two.post('/extensions/signin/passkey/enter', answer)).data.problem);
        is('without a question', 'passkey_old', (await new Browser().post('/extensions/signin/passkey/enter', answer)).data.problem);
        is('the older question', 'passkey_failed', (await one.post('/extensions/signin/passkey/enter', key.use(first))).data.problem);
        const { data: third } = await one.post('/extensions/signin/passkey/ask');
        const same = key.use(third);
        const three = await Promise.all([1, 2, 3].map(() => {
            const twin = new Browser();
            twin.jar = new Map(one.jar);
            return twin.post('/extensions/signin/passkey/enter', same);
        }));
        is('three at the same moment, one gets in', 1, three.filter(({ status, data }) => status === 200 && data.complete).length);

        // A second one, that is copied between devices and never counts.
        await calm();
        const phone = new Device(0x1d, false);
        const { data: next } = await mira.post(`${own}/ask`, word);
        is('one handle for one person', [asked.user.id, 1], [next.user.id, next.excludeCredentials.length]);
        is('second', 201, (await mira.post(own, { ...phone.make(next), name: '' })).status);
        is('comes in twice without counting', ['mira', 'mira'], [(await enter({}, {}, phone))[0], (await enter({}, {}, phone))[0]]);
        await calm();
        const olaf = new Browser();
        await olaf.password('olaf');
        const { data: his } = await olaf.post(`${own}/ask`, word);
        is('somebody else has another handle', false, his.user.id === asked.user.id);
        is('and cannot take a known passkey', 'passkey_failed', (await olaf.post(own, { ...key.make(his), name: 'x' })).data.problem);
        key.handle = asked.user.id;
        const { data: bad } = await mira.post(`${own}/ask`, word);
        is('made on another page', 'passkey_failed', (await mira.post(own, { ...new Device().make(bad, { origin: 'https://evil.example' }), name: 'x' })).data.problem);
        const { data: weak } = await mira.post(`${own}/ask`, word);
        is('made without a finger or PIN', 'passkey_failed', (await mira.post(own, { ...new Device().make(weak, { flags: 0x41 }), name: 'x' })).data.problem);

        // The second step of the panel stays.
        await calm();
        const theo = new Browser();
        const step = await theo.password('theo');
        await theo.post('/auth/login/checkpoint', { confirmation_token: step.data.data.confirmation_token, authentication_code: await tool('totp') });
        const his2 = new Device();
        await theo.post(own, { ...his2.make((await theo.post(`${own}/ask`, word)).data), name: 'Theo' });
        await tool('run', { sql: 'update users set totp_authenticated_at = null' });
        const [nobody, , half] = await enter({}, {}, his2);
        const { checkpoint } = await half.state();
        is('two-factor is still asked', [null, 'string'], [nobody, typeof checkpoint]);
        const done = await half.post('/auth/login/checkpoint', { confirmation_token: checkpoint, authentication_code: await tool('totp') });
        is('in after both', [200, 'theo'], [done.status, await half.who()]);

        // Taking them away
        await calm();
        const list = (await admin.get(`${api}/passkeys`)).data;
        is('the owner sees them, without keys', [3, false], [list.total, /public_key|credential|handle/.test(JSON.stringify(list))]);
        is('and finds one', ['theo'], (await admin.get(`${api}/passkeys?search=theo`)).data.people.map(({ username }) => username));
        is('% finds nothing', 0, (await admin.get(`${api}/passkeys?search=%25`)).data.total);
        const [mine1, mine2] = (await mira.get('/extensions/signin/account')).data.passkeys.mine;
        is("not somebody else's", 404, (await olaf.post(`${own}/${mine1.id}`, word, 'DELETE')).status);
        is('needs the password as well', 'need_password', (await mira.post(`${own}/${mine1.id}`, {}, 'DELETE')).data.problem);
        is('gone', [204, [null, 'passkey_unknown']], [(await mira.post(`${own}/${mine1.id}`, word, 'DELETE')).status, (await enter()).slice(0, 2)]);
        is('the owner takes one', [204, 404], [(await admin.post(`${api}/passkeys/${list.people.find(({ username }) => username === 'theo').id}`, undefined, 'DELETE')).status, (await admin.post(`${api}/passkeys/${mine1.id}`, undefined, 'DELETE')).status]);
        await admin.post(`${api}/options`, { passkeys: false }, 'PATCH');
        is('switched off: nobody comes in', 404, (await new Browser().post('/extensions/signin/passkey/ask')).status);
        await calm();
        is('switched off: still to be removed', [204, 0], [(await mira.post(`${own}/${mine2.id}`, word, 'DELETE')).status, (await rows('select id from signin_passkeys')).length]);
    },
    async 'a passkey as one of several ways in'() {
        await tool('passkeys', { on: true });
        const one = await add(oidc, { rules: { create: true } });
        const own = '/extensions/signin/account/passkeys';
        const word = { password: 'only-for-tests-1' };
        const addKey = async (browser, proof = {}) => {
            const device = new Device();
            const { status } = await browser.post(own, { ...device.make((await browser.post(`${own}/ask`, proof)).data), name: 'Key' });
            if (status !== 201) throw new Error('No passkey was made.');

            return device;
        };
        // Somebody who came through a provider and never had a password.
        const kim = await enterAs('oidc', { sub: 'kim', name: 'Kim', username: 'kim', email: 'kim@example.test', verified: true });
        is('new person', 'kim', await kim.who());
        await addKey(kim);
        const look = async () => (await kim.get('/extensions/signin/account')).data;
        const { links: [link], passkeys: { mine: [key] } } = await look();
        await tool('passkeys', { on: false });
        is('the link is the last way while passkeys are off', 'last_way', (await kim.post(`/extensions/signin/account/links/${link.id}`, {}, 'DELETE')).data.problem);
        await tool('passkeys', { on: true });
        await change(one, { enabled: false });
        is('the passkey is the last way while the provider is off', 'last_way', (await kim.post(`${own}/${key.id}`, {}, 'DELETE')).data.problem);
        await change(one, { enabled: true });
        const both = await Promise.all([kim.post(`/extensions/signin/account/links/${link.id}`, {}, 'DELETE'), kim.post(`${own}/${key.id}`, {}, 'DELETE')]);
        is('two clicks at once leave one way', [204, 409], both.map(({ status }) => status).sort());
        is('all at once needs a password', 'last_way', (await kim.post('/extensions/signin/account/links', {}, 'DELETE')).data.problem);

        // Somebody changes the password because another person may know it.
        await calm();
        const mira = new Browser();
        await mira.password('mira');
        await addKey(mira, word);
        is('nothing to say yet', false, (await mira.get('/extensions/signin/account')).data.changed);
        await mira.post('/api/client/account/password', { current_password: 'only-for-tests-1', password: 'only-for-tests-2', password_confirmation: 'only-for-tests-2' }, 'PUT');
        await calm();
        const again = new Browser();
        await again.password('mira', 'only-for-tests-2');
        is('asked to look at it', true, (await again.get('/extensions/signin/account')).data.changed);
        await again.post('/extensions/signin/account/keep');
        is('kept', false, (await again.get('/extensions/signin/account')).data.changed);
        is('all away', [204, 0], [(await again.post('/extensions/signin/account/links', { password: 'only-for-tests-2' }, 'DELETE')).status, (await again.get('/extensions/signin/account')).data.passkeys.mine.length]);

        // Not without end
        await calm();
        const olaf = new Browser();
        await olaf.password('olaf');
        await addKey(olaf, word);
        const [{ id, handle }] = await rows("select p.id, p.handle from signin_passkeys p join users u on u.id = p.user_id where u.username = 'olaf'");
        for (let i = 0; i < 18; i++) await tool('run', { sql: "insert into signin_passkeys (user_id, print, credential, handle, public_key, transports, name) select user_id, ?, ?, ?, public_key, transports, 'Copy' from signin_passkeys where id = ?", with: [createHash('sha256').update(String(i)).digest('hex'), `c${i}`, handle, id] });
        // Two windows at 19: only one may make the twentieth.
        const windows = [];
        for (let i = 0; i < 2; i++) {
            await calm();
            const window = new Browser();
            await window.password('olaf');
            windows.push([window, new Device().make((await window.post(`${own}/ask`, word)).data)]);
        }
        const made = await Promise.all(windows.map(([window, body]) => window.post(own, { ...body, name: 'x' })));
        is('twenty at most', [201, 409], made.map(({ status }) => status).sort());
        is('the next is not even asked', 'passkey_many', (await olaf.post(`${own}/ask`, word)).data.problem);
        await tool('leave', { username: 'olaf' });
        is('a deleted person leaves none', 0, (await rows('select id from signin_passkeys where user_id not in (select id from users)')).length);
        await calm();
        const kimAgain = new Browser();
        await tool('forgotten');
        await kimAgain.get('/auth/login');
        is('after a removal nobody comes in with an old one', 404, (await kimAgain.post('/extensions/signin/passkey/ask')).status);
    },
    async 'a passkey from an earlier address of the panel is no way in'() {
        await tool('passkeys', { on: true });
        const one = await add(oidc, { rules: { create: true } });
        const own = '/extensions/signin/account/passkeys';
        const kim = await enterAs('oidc', { sub: 'kim', name: 'Kim', username: 'kim', email: 'kim@example.test', verified: true });
        const make = async () => (await kim.post(own, { ...new Device().make((await kim.post(`${own}/ask`)).data), name: 'Key' })).status;
        const look = async () => (await kim.get('/extensions/signin/account')).data;
        const only = async (where) => (await admin.get(`${api}/${where}`)).data.people.map((person) => person.only);
        is('made', 201, await make());
        const { links: [link], passkeys: { mine: [old] } } = await look();
        is('works', [true, false], [old.works, (await only(`providers/${one.id}/people`))[0]]);
        await tool('run', { sql: "update signin_passkeys set home = 'old.example.test'" });
        is('the person sees it, and it is not in the way of a new one', [false, []], [(await look()).passkeys.mine[0].works, (await kim.post(`${own}/ask`)).data.excludeCredentials]);
        is('the owner sees that the link is the only way', [[true], [false]], [await only(`providers/${one.id}/people`), await only('passkeys')]);
        is('the link is the last way', 'last_way', (await kim.post(`/extensions/signin/account/links/${link.id}`, {}, 'DELETE')).data.problem);
        await change(one, { enabled: false });
        is('the old one can always go', 204, (await kim.post(`${own}/${old.id}`, {}, 'DELETE')).status);
        await calm();
        is('a new one', [201, [false, true]], [await make(), [(await look()).passkeys.on === false, (await look()).passkeys.mine[0].works]]);
        is('no link counts whose provider is off', [[false], [true]], [await only(`providers/${one.id}/people`), await only('passkeys')]);
    },
    async 'Sign-up has the last word about new accounts'() {
        if (!(await tool('signup', { way: 'open' }))) return console.log('   Sign-up is not installed here, so this was not tried.');
        await add(oidc, { rules: { create: true } });
        const enter = async (email) => {
            await calm();
            await control({ person: { sub: email, name: 'Kim', username: 'kim', email, verified: true } });
            const browser = new Browser();
            await browser.enter('oidc');

            return [Boolean(await browser.who()), await message(browser)];
        };
        is('open', [true, null], await enter('kim1@example.test'));
        for (const way of ['closed', 'approval', 'invite']) {
            await tool('signup', { way });
            is(way, [false, way === 'closed' ? 'signup_closed' : 'signup_first'], await enter(`${way}@example.test`));
        }
        await tool('signup', { way: 'domains', more: { domains: ['house.test'] } });
        is('other domain', [false, 'domain_missing'], await enter('kim@example.test'));
        is('right domain', [true, null], await enter('kim@house.test'));
        await tool('signup', { way: 'open', more: { blocked: ['throwaway.test'] } });
        is('blocked domain', [false, 'signup_blocked'], await enter('kim@throwaway.test'));
        is('the owner reads it', 'open', (await admin.get(api)).data.signup);
    },
};

const only = process.argv[2] ?? '';
for (const [name, run] of Object.entries(parts)) {
    if (!name.includes(only)) continue;
    part = name;
    await tool('fresh');
    await control(undefined, 'DELETE');
    admin = new Browser();
    await admin.password('admin');
    try {
        await run();
    } catch (error) {
        wrong++;
        console.log(`WRONG ${name}: ${error.stack}`);
    }
    console.log(`done: ${name}`);
}
console.log(wrong ? `${wrong} of ${count} wrong` : `All ${count} right.`);
helper.kill();
process.exit(wrong ? 1 : 0);
