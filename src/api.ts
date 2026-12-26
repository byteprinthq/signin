import { http } from '@pterodactyl/sdk';
import type { Kind } from './shown';
import type { Words } from './words';

export const admin = '/api/admin/extensions/signin';
export const open = '/extensions/signin';

export type Names = Record<string, string | number>;

/** Something PHP said with a word of ours instead of a sentence. */
export interface Said {
    why: string;
    names: Names;
}

export interface Rules {
    link_by_email: boolean;
    create: boolean;
    domains: string[];
    servers: string[];
    /** Look at both lists again at every sign-in. */
    again: boolean;
    name: 'provider' | 'email' | 'neutral';
}

export interface Provider {
    id: number;
    slug: string;
    kind: Kind;
    label: string;
    enabled: boolean;
    main: boolean;
    client_id: string;
    addresses: Record<string, string>;
    fields: Record<string, string>;
    rules: Rules;
    has_secret: boolean;
    redirect: string;
    mark: string | null;
    people: number;
    gone: number;
    last_problem: (Said & { at: string }) | null;
}

export type SignUp = 'open' | 'domains' | 'invite' | 'approval' | 'closed' | null;

export interface Overview {
    home: string;
    above: boolean;
    /** Whether the owner wants them, whether they can work at this address, and how many people have one. */
    passkeys: { on: boolean; possible: boolean; people: number };
    mail: boolean;
    /** Providers of an earlier install wait for a decision. */
    found: boolean;
    /** How the extension Sign-up lets people in; null without it. */
    signup: SignUp;
    privateOrigins: string[];
    providers: Provider[];
}

export interface Tested {
    id: string;
    name: string;
    username: string;
    email: string | null;
    verified: boolean;
    servers: number | null;
}

export interface State {
    message: (Said & { tone: 'good' | 'bad' }) | null;
    checkpoint: string | null;
    person: { provider: string; name: string; email: string; sent: boolean; domains: string[]; link: boolean; needs: boolean } | null;
    tested: Tested | null;
}

interface Answer {
    status?: number;
    data?: { problem?: string; names?: Names; errors?: { detail?: string; meta?: { source_field?: string; rule?: string } }[] };
}

const answer = (error: unknown): Answer => (error as { response?: Answer } | null)?.response ?? {};

export const problemOf = (error: unknown): string | undefined => answer(error).data?.problem;

/** A word from PHP as a sentence. What people see is in "problem", what only the owner sees in "check". */
export function sentence({ t }: Words, { why, names }: Said): string {
    for (const group of ['problem', 'check']) {
        const text = t(`${group}.${why}`, names);
        if (text !== `${group}.${why}`) return text;
    }

    return t('problem.broken');
}

export function explain(words: Words, error: unknown): string {
    const { status, data } = answer(error);
    if (data?.problem) return sentence(words, { why: data.problem, names: data.names ?? {} });
    if (status === 429) return words.t('problem.too_many');
    if (status === undefined) return words.t((error as { code?: string } | null)?.code === 'ECONNABORTED' ? 'wrong.late' : 'wrong.away');

    // The panel has only English for the rest.
    return words.t(status === 401 || status === 403 || status === 419 ? 'wrong.session' : status === 404 ? 'problem.provider_gone' : 'problem.broken');
}

/** What every field of ours expects, by the beginning of its name. */
const expected: [string, string][] = [
    ['slug', 'moved'],
    ['addresses', 'address'],
    ['client', 'signs'],
    ['fields.scopes', 'signs'],
    ['fields.tenant', 'tenant'],
    ['fields', 'path'],
    ['label', 'label'],
    ['email', 'email'],
];

/** The complaints about a form, by field, in the language of the page. The panel itself would answer in English. */
export function complaints({ t }: Words, error: unknown): Record<string, string> {
    const found: Record<string, string> = {};
    for (const { detail = '', meta } of answer(error).data?.errors ?? []) {
        const field = meta?.source_field;
        if (!field) continue;
        const word = detail.startsWith('wrong.') ? detail : `wrong.${meta.rule?.startsWith('required') ? 'needed' : (expected.find(([start]) => field.startsWith(start))?.[1] ?? 'other')}`;
        found[field] ??= t(word);
    }

    return found;
}

/** Nobody looks at a turning wheel for longer than this. */
export const soon = { timeout: 10000 };

/** Leaves the panel for a provider. The page stays busy until it is gone. */
export async function leave(path: string, body: Record<string, unknown> = {}): Promise<void> {
    const { data } = await http.post<{ url: string }>(`${open}${path}`, body, { timeout: 20000 });
    window.location.assign(data.url);
    await new Promise(() => {});
}

/** The way back ends with #signin. Only then there is something to ask for, and only once. */
let returned: Promise<State> | null = null;

export function cameBack(): Promise<State> | null {
    if (!returned && window.location.hash === '#signin') {
        returned = http.get<State>(`${open}/state`).then(({ data }) => data);
        window.addEventListener('hashchange', () => (returned = null), { once: true });
    }

    return returned;
}

export const forgetReturn = () => (returned = null);
