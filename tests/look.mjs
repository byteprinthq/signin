// The work of look.sh.
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [project, what = 'start', ...more] = process.argv.slice(2);
if (!/^[a-z][a-z0-9-]{2,40}$/.test(project ?? '')) {
    console.log(readFileSync(fileURLToPath(new URL('look.sh', import.meta.url)), 'utf8').match(/^# .*|^#   .*/gm).join('\n').replace(/^# ?/gm, ''));
    process.exit(1);
}
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const memory = `${root}/.look/${project}`;
const box = `${project}-panel-1`;
const env = { ...process.env, MSYS_NO_PATHCONV: '1' };
const docker = (...parts) => execFileSync('docker', parts, { env, encoding: 'utf8' });
const password = 'only-for-tests-1';

// Who can be chosen at the pretended provider.
const people = [
    { sub: 'mira-1', name: 'Mira Vogel', username: 'mira', email: 'mira@example.test', verified: true, note: 'is linked with the account mira' },
    { sub: 'theo-1', name: 'Theo Lang', username: 'theo', email: 'theo@example.test', verified: true, note: 'is linked with theo, who has two-factor' },
    { sub: 'lena-1', name: 'Lena Roth', username: 'lena', email: 'lena@example.test', verified: true, note: 'is linked with lena, who has no password: this is her last way in' },
    { sub: 'sami-1', name: 'Sami Haddad', username: 'sami', email: 'sami@example.test', verified: true, note: 'is new and has a confirmed address' },
    { sub: 'nour-1', name: 'Nour Khalil', username: 'nour', email: 'nour@example.test', verified: false, note: 'is new, the address is not confirmed: a code comes by mail' },
    { sub: 'else-1', name: 'Somebody Else', username: 'else', email: 'olaf@example.test', verified: true, note: 'has the address of olaf, who is not linked' },
];
const links = { mira: ['mira-1', 'Mira Vogel'], theo: ['theo-1', 'Theo Lang'], lena: ['lena-1', 'Lena Roth'] };

const remember = () => (existsSync(`${memory}.json`) ? JSON.parse(readFileSync(`${memory}.json`, 'utf8')) : null);
const freePort = () =>
    new Promise((done, fail) => {
        const server = createServer().once('error', fail).listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            server.close(() => done(port));
        });
    });

/** A small range nobody uses: docker gives every project a large one, and runs out of them. */
function freeRange() {
    const number = (address) => address.split('.').reduce((sum, part) => sum * 256 + Number(part), 0);
    const ids = docker('network', 'ls', '-q').split(/\s+/).filter(Boolean);
    const used = docker('network', 'inspect', '--format', '{{range .IPAM.Config}}{{.Subnet}} {{end}}', ...ids).split(/\s+/).filter((one) => /^\d+\./.test(one))
        .map((one) => [number(one.split('/')[0]), 2 ** (32 - Number(one.split('/')[1]))]);
    for (let tries = 0; tries < 200; tries++) {
        const range = `10.${200 + Math.floor(Math.random() * 50)}.${Math.floor(Math.random() * 256)}.0`;
        if (used.every(([from, size]) => number(range) + 256 <= from || number(range) >= from + size)) return `${range}/24`;
    }
    throw new Error('No free address range was found.');
}

const variables = ({ panelPort, providerPort }) => ({ PANEL_HOST: `${project}.localhost`, PANEL_PORT: String(panelPort), PROVIDER_PORT: String(providerPort), PEOPLE: JSON.stringify(people) });
const compose = (kept, ...parts) => {
    const { status } = spawnSync('docker', ['compose', '-p', project, '-f', `${root}/tests/compose.yml`, '-f', `${memory}.yml`, ...parts], { env: { ...env, ...variables(kept) }, stdio: ['ignore', 'inherit', 'inherit'] });
    if (status !== 0) throw new Error(`docker compose ${parts[0]} ended with ${status}`);
};

const tool = (asked) => {
    docker('cp', `${root}/tests/tool.php`, `${box}:/tmp/signin-tool.php`);
    const answer = execFileSync('docker', ['exec', '-i', '-u', 'nginx', box, 'php', '/tmp/signin-tool.php'], { env, encoding: 'utf8', input: `${JSON.stringify(asked)}\n` }).trim();
    if (!answer.startsWith('OK ')) throw new Error(answer);

    return JSON.parse(answer.slice(3));
};

function install() {
    const own = `${root}/../node_modules/vite/bin/vite.js`;
    const built = existsSync(own) ? spawnSync('node', [own, 'build', '--logLevel', 'warn'], { cwd: root, stdio: 'inherit' }) : spawnSync('npx', ['vite', 'build'], { cwd: root, stdio: 'inherit', shell: true });
    if (built.status !== 0) throw new Error('The build failed.');
    const { status } = spawnSync(process.env.BYP ?? 'byp', ['install', '.', '--yes'], { cwd: root, env: { ...env, BYP_PANEL: `docker:${box}` }, stdio: ['ignore', 'inherit', 'inherit'] });
    if (status !== 0) throw new Error('byp could not install it.');
}

function providers(name, { providerPort }) {
    const outside = `http://localhost:${providerPort}`;
    const inside = 'http://provider:8080';
    const oidc = (slug, label, more = {}) => ({ kind: 'oidc', slug, label, addresses: { issuer: inside }, rules: { create: true }, ...more });
    const zrzur = (slug, label) => ({ kind: 'zrzur', slug, label, addresses: { app: `${outside}/zrzur`, api: `${inside}/zrzur` }, rules: { create: true } });
    const plain = (slug, label) => ({ kind: 'oauth', slug, label, addresses: { authorize: `${outside}/plain/authorize`, token: `${inside}/plain/token`, profile: `${inside}/plain/me` }, fields: { id: 'user.id', name: 'user.name', email: 'user.email', verified: 'user.email_ok' } });

    return {
        one: [oidc('oidc', 'Northwind Games')],
        six: [
            oidc('oidc', 'Northwind Games'),
            zrzur('zrzur', 'Zrzur'),
            plain('oauth', 'The shop where everybody pays the rent'),
            oidc('oidc-2', 'Freundeskreis der langen Vereinsnamen eV', { rules: {} }),
            oidc('oidc-3', 'Donaudampfschifffahrtsgesellschaftsclub'),
            zrzur('zrzur-2', 'مجتمع الألعاب الجماعية في المدينة'),
        ],
        // One of each, to see the logos. The keys of the known ones are made up, so their buttons lead to a refusal there.
        all: [
            zrzur('zrzur', 'Zrzur'),
            ...[['google', 'Google'], ['microsoft', 'Microsoft'], ['github', 'GitHub'], ['gitlab', 'GitLab'], ['twitch', 'Twitch'], ['steam', 'Steam']].map(([kind, label]) => ({ kind, slug: kind, label, client_id: 'made-up' })),
            oidc('oidc', 'Northwind Games'),
            plain('oauth', 'The shop'),
        ],
        away: [oidc('oidc', 'Northwind Games'), oidc('oidc-2', 'Closed door', { addresses: { issuer: 'http://provider:8081' } }), oidc('oidc-3', 'Never answers', { addresses: { issuer: 'http://provider:8082' } })],
    }[name];
}

const set = (name, kept) => tool({ do: 'set', providers: providers(name, kept), links });

function tell({ panelPort, providerPort }) {
    const panel = `http://${project}.localhost:${panelPort}`;
    const own = `tests/look.sh ${project}`;
    console.log(`
Panel          ${panel}
Owner page     ${panel}/panel/signin
Account page   ${panel}/account
Provider       http://localhost:${providerPort} (in the setup: issuer http://provider:8080, client ID panel, secret only-for-tests)

People of the panel, all with the test password ${password}:
  admin   administrator          mira    linked
  olaf    administrator, not linked   theo    linked, two-factor (${own} totp)
  lena    has no password, her link is her last way in: come in through the provider

What to try
  Sign in through "Northwind Games" and choose who you are there. Sami is new and comes in at once. Nour is new and gets a code:
    ${own} code nour@example.test
  "Do not allow it" at the provider. Somebody Else, whose address belongs to olaf.
  Account page as mira: unlink and link again. As lena: unlink, which is refused.
  ${own} six     six providers with long names. In "Freundeskreis …" nobody new is let in.
  ${own} all     one provider of each kind, with its logo.
  ${own} away    one closed door and one that never answers: sign in with them, and check them on the owner page.
  ${own} language mira ar
Take it away again: ${own} clean`);
}

const kept = remember();
if (what === 'start') {
    const now = kept ?? { panelPort: await freePort(), providerPort: await freePort(), range: freeRange() };
    mkdirSync(dirname(memory), { recursive: true });
    writeFileSync(`${memory}.json`, JSON.stringify(now));
    writeFileSync(`${memory}.yml`, `networks: { default: { ipam: { config: [{ subnet: ${now.range} }] } } }\n`);
    compose(now, 'up', '-d', '--wait');
    // The panel's own tables first: without them there is nothing to install into.
    docker('exec', '-u', 'nginx', box, 'php', '/app/artisan', 'migrate', '--force', '--seed');
    install();
    tool({ do: 'fresh' });
    set('one', now);
    tell(now);
} else if (!kept) {
    console.log(`There is no "${project}". Start it first: tests/look.sh ${project}`);
    process.exit(1);
} else if (what === 'clean') {
    compose(kept, 'down', '-v', '--remove-orphans');
    rmSync(`${memory}.json`);
    rmSync(`${memory}.yml`);
    console.log(`"${project}" is gone.`);
} else if (what === 'install') install();
else if (what === 'totp') console.log(tool({ do: 'totp' }));
else if (what === 'code') console.log(tool({ do: 'letters', to: more[0] }).at(-1)?.code ?? 'No letter with a code yet.');
else if (what === 'language') console.log(`changed: ${tool({ do: 'language', username: more[0], language: more[1] })}`);
else if (what === 'unit') {
    docker('cp', `${root}/tests/unit.php`, `${box}:/tmp/signin-unit.php`);
    process.exitCode = spawnSync('docker', ['exec', '-u', 'nginx', box, 'php', '/tmp/signin-unit.php'], { env, stdio: 'inherit' }).status ?? 1;
} else if (what === 'test') process.exitCode = spawnSync('node', [`${root}/tests/flow.mjs`, ...more], { env: { ...env, ...variables(kept), PROJECT: project }, stdio: 'inherit' }).status ?? 1;
else if (providers(what, kept)) {
    set(what, kept);
    console.log(`The providers are now: ${providers(what, kept).map((one) => one.label).join(', ')}`);
} else tell(kept);
