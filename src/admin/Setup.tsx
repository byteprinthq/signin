import { useEffect, useState, type FormEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Alert, Button, http, Input, Select, Spinner, Switch, TextArea } from '@pterodactyl/sdk';
import Box, { Foot } from '../Box';
import Field, { useFirstWrong } from '../Field';
import { admin, complaints, explain, leave, soon, type Provider, type Rules, type SignUp } from '../api';
import Mark from '../Mark';
import type { Kind } from '../shown';
import { useWords } from '../words';
import Findings, { type Finding } from './Findings';
import Picture from './Picture';
import Redirect from './Redirect';

const kinds: Kind[] = ['zrzur', 'google', 'microsoft', 'github', 'gitlab', 'twitch', 'steam', 'oidc', 'oauth'];
const names: Record<Kind, string> = { zrzur: 'Zrzur', google: 'Google', microsoft: 'Microsoft', github: 'GitHub', gitlab: 'GitLab', twitch: 'Twitch', steam: 'Steam', oidc: 'OpenID Connect', oauth: 'OAuth 2' };

/** Where the provider hands out its keys. Your own provider has no address we could know. */
const keys: Partial<Record<Kind, string>> = {
    zrzur: 'https://app.zrzur.com/developers',
    google: 'https://console.developers.google.com/auth/clients',
    microsoft: 'https://entra.microsoft.com',
    github: 'https://github.com/settings/developers',
    gitlab: 'https://gitlab.com/-/user_settings/applications',
    twitch: 'https://dev.twitch.tv/console',
};

/** Of these an address of one's own can be used instead of the known one, behind a switch. */
const ownable = (kind: Kind) => kind === 'zrzur' || kind === 'gitlab';

/** These say nothing about whose an e-mail address is: PHP never recognises anybody by one from there. */
const vouches = (kind: Kind) => kind !== 'zrzur' && kind !== 'microsoft' && kind !== 'steam';

const secretMaybe = (kind: Kind) => kind === 'zrzur' || kind === 'oidc';

/** The boxes for addresses, and what they are filled with when nothing is given. */
const boxes: Partial<Record<Kind, { name: string; hint: string; needed: boolean }[]>> = {
    zrzur: [
        { name: 'app', hint: 'https://app.zrzur.com', needed: false },
        { name: 'api', hint: 'https://api.zrzur.com', needed: false },
    ],
    gitlab: [{ name: 'issuer', hint: 'https://gitlab.example.com', needed: true }],
    oidc: [{ name: 'issuer', hint: 'https://login.example.com/realms/main', needed: true }],
    oauth: [
        { name: 'authorize', hint: 'https://shop.example.com/oauth/authorize', needed: true },
        { name: 'token', hint: 'https://shop.example.com/api/oauth/token', needed: true },
        { name: 'profile', hint: 'https://shop.example.com/api/me', needed: true },
    ],
};

/** For these we have no logo, so the owner may give one. */
const takesPicture = (kind: Kind) => kind === 'oidc' || kind === 'oauth';

/** Whom Microsoft lets in, in its own words for the address. The first is what counts when nothing is said. */
const audiences = ['common', 'organizations', 'consumers'];

const steps = ['kind', 'keys', 'people', 'check'] as const;

/** One card for everything: a new provider is walked through step by step, an old one can be opened at any step. */
export default function Setup({ start, step: first, signup, onClose }: { start: Provider | null; step?: number; signup: SignUp; onClose: () => void }) {
    const { t } = useWords();
    const [provider, setProvider] = useState(start);
    const [kind, setKind] = useState<Kind | undefined>(start?.kind);
    const [step, setStep] = useState(start ? (first ?? 1) : 0);
    const label = provider?.label ?? (kind && names[kind]);

    return (
        <Box open preventExternalClose onClose={onClose} title={step === 0 ? t('setup.title') : t(`setup.${steps[step]}_title` as string, { provider: label ?? '' })}>
            <ol className='signin-steps signin:mt-1 signin:mb-4 signin:flex signin:flex-wrap signin:gap-x-4 signin:text-sm' aria-label={t('setup.steps')}>
                {steps.map((name, index) => {
                    const open = index !== step && (provider ? index > 0 : index === 0 && step === 1);

                    return (
                        <li key={name} aria-current={index === step ? 'step' : undefined}>
                            <button
                                type='button'
                                disabled={!open}
                                onClick={() => setStep(index)}
                                className={`signin-step-name signin:min-h-10 signin:border-b-2 signin:tabular-nums ${index === step ? 'signin:border-primary signin:text-foreground' : 'signin:border-transparent signin-quiet'} ${open ? 'signin:cursor-pointer signin:hover:text-foreground' : ''}`}
                            >
                                {index + 1}. {t(`setup.step_${name}` as string)}
                            </button>
                        </li>
                    );
                })}
            </ol>
            {step === 0 && (
                <Kinds
                    onPick={(picked) => {
                        setKind(picked);
                        setStep(1);
                    }}
                />
            )}
            {step === 1 && kind && (
                <Keys
                    key={kind}
                    kind={kind}
                    provider={provider}
                    onClose={onClose}
                    onSaved={(saved) => {
                        setProvider(saved);
                        setStep(2);
                    }}
                />
            )}
            {step === 2 && provider && (
                <Who
                    provider={provider}
                    signup={signup}
                    onBack={() => setStep(1)}
                    onSaved={(saved) => {
                        setProvider(saved);
                        setStep(3);
                    }}
                />
            )}
            {step === 3 && provider && <Check provider={provider} onChange={setProvider} onBack={() => setStep(2)} onClose={onClose} />}
        </Box>
    );
}

function Kinds({ onPick }: { onPick: (kind: Kind) => void }) {
    const { t } = useWords();

    return (
        <ul className='signin-kinds signin:grid signin:gap-2 signin:sm:grid-cols-2'>
            {kinds.map((kind) => (
                <li key={kind} className={kind === 'zrzur' ? 'signin:sm:col-span-2' : undefined}>
                    <button
                        type='button'
                        onClick={() => onPick(kind)}
                        className='signin-kind-choice signin:flex signin:h-full signin:w-full signin:cursor-pointer signin:flex-col signin:rounded-lg signin:border signin:border-border signin:bg-card signin:p-3 signin:text-start signin:hover:border-primary signin:focus-visible:border-primary'
                    >
                        <span className='signin:flex signin:items-center signin:gap-2 signin:font-medium'>
                            <Mark kind={kind} />
                            {names[kind]}
                        </span>
                        <span className='signin:mt-1 signin:text-sm signin-quiet'>{t(`kind.${kind}` as string)}</span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

function Keys({ kind, provider, onSaved, onClose }: { kind: Kind; provider: Provider | null; onSaved: (provider: Provider) => void; onClose: () => void }) {
    const words = useWords();
    const { t } = words;
    const [label, setLabel] = useState(provider?.label ?? (kind === 'oidc' || kind === 'oauth' ? '' : names[kind]));
    const [client, setClient] = useState(provider?.client_id ?? '');
    const [secret, setSecret] = useState('');
    const [addresses, setAddresses] = useState<Record<string, string>>(provider?.addresses ?? {});
    const [fields, setFields] = useState<Record<string, string>>(provider?.fields ?? { id: 'id', name: 'name', email: 'email', verified: '', scopes: '' });
    const [own, setOwn] = useState(!ownable(kind) || Object.keys(provider?.addresses ?? {}).length > 0);
    const [mark, setMark] = useState(provider?.mark ?? null);
    // Microsoft: one organisation, named by its ID or its domain, instead of one of the three kinds of accounts.
    const [one, setOne] = useState(!['', ...audiences].includes(provider?.fields['tenant'] ?? ''));
    const [busy, setBusy] = useState<'check' | 'save'>();
    const [lines, setLines] = useState<Finding[]>();
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [problem, setProblem] = useState<string>();
    const form = useFirstWrong(wrong);
    // Asked for once: the address must not change while the owner enters it at the provider. The draft makes a second press, or
    // one after an answer that came too late, save the same provider again instead of another one.
    const {
        data: next,
        error: noNext,
        refetch,
    } = useQuery({
        queryKey: ['signin-next', kind],
        queryFn: async () => (await http.get<{ slug: string; redirect: string; draft: string }>(`${admin}/next/${kind}`, soon)).data,
        enabled: !provider,
        staleTime: Infinity,
        gcTime: 0,
    });
    const redirect = provider?.redirect ?? next?.redirect;
    // A Zrzur or GitLab of the owner's own hands out its keys itself.
    const home = ownable(kind) && own ? (addresses[kind === 'zrzur' ? 'app' : 'issuer'] ?? '').trim().replace(/\/+$/, '') : '';
    const page = /^https?:\/\/./.test(home) ? `${home}${kind === 'zrzur' ? '/developers' : '/-/user_settings/applications'}` : keys[kind];

    /** Both buttons send the same form: "Check" asks the provider with it, "Save" keeps it. */
    const send = async (what: 'check' | 'save') => {
        if (busy) return;
        setProblem(undefined);
        setLines(undefined);
        const keyless = kind === 'steam';
        const secretNeeded = !provider?.has_secret && !keyless && !secretMaybe(kind);
        const needed: Record<string, string> = { ...(!keyless && { client_id: client }), label, ...(kind === 'microsoft' && one && { 'fields.tenant': fields['tenant'] ?? '' }), ...(secretNeeded && { client_secret: secret }), ...(kind === 'oauth' && { 'fields.id': fields['id'] ?? '' }) };
        for (const box of (own && boxes[kind]) || []) if (box.needed) needed[`addresses.${box.name}`] = addresses[box.name] ?? '';
        const empty = Object.entries(needed).filter(([, value]) => !value.trim());
        setWrong(Object.fromEntries(empty.map(([name]) => [name, t('wrong.needed')])));
        if (empty.length) return;
        setBusy(what);
        const body = {
            label: label.trim(),
            ...(!keyless && { client_id: client.trim(), client_secret: secret.trim() }),
            ...(boxes[kind] && { addresses: own ? Object.fromEntries(Object.entries(addresses).map(([name, value]) => [name, value.trim()])) : {} }),
            ...(kind === 'oauth' && { fields }),
            ...(kind === 'microsoft' && { fields: { tenant: (fields['tenant'] ?? '').trim() } }),
            // A picture that is already there comes back as an address, and is not sent again.
            ...(takesPicture(kind) && mark !== (provider?.mark ?? null) && { mark }),
            ...(!provider && { kind, slug: next?.slug, draft: next?.draft }),
        };
        try {
            if (what === 'check') {
                setLines((await http.post<{ lines: Finding[] }>(`${admin}/try${provider ? `/${provider.id}` : ''}`, body, { timeout: 30000 })).data.lines);
            } else {
                onSaved((provider ? await http.patch<Provider>(`${admin}/providers/${provider.id}`, body, soon) : await http.post<Provider>(`${admin}/providers`, body, soon)).data);
            }
        } catch (error) {
            const found = complaints(words, error);
            setWrong(found);
            if (found['slug']) void refetch();
            if (!Object.keys(found).length || found['slug']) setProblem(found['slug'] ?? explain(words, error));
        }
        setBusy(undefined);
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        void send('save');
    };

    return (
        <form onSubmit={submit} onChange={() => setLines(undefined)} ref={form} noValidate className='signin-keys signin:flex signin:flex-col signin:gap-4'>
            <div>
                {page && (
                    <a href={page} target='_blank' rel='noopener noreferrer' className='signin:inline-flex signin:min-h-10 signin:items-center signin:text-sm signin:underline signin:underline-offset-4'>
                        {t('setup.open_keys', { provider: names[kind] })}
                    </a>
                )}
                {kind === 'steam' ? (
                    <p className='signin-how signin:text-sm'>{t('how.steam')}</p>
                ) : (
                    <ol className='signin-how signin:list-decimal signin:space-y-1 signin:ps-5 signin:text-sm'>
                        {[1, 2, 3].map((number) => (
                            <li key={number}>{t(`how.${kind}_${number}` as string)}</li>
                        ))}
                    </ol>
                )}
            </div>
            <Redirect kind={kind} address={redirect} problem={noNext} onAgain={() => void refetch()} />
            {own &&
                boxes[kind]?.map(({ name, hint }) => (
                    <Field key={name} label={t(`address.${kind === 'gitlab' ? 'gitlab' : name}` as string)} help={kind === 'oidc' ? t('address.issuer_text') : undefined} problem={wrong[`addresses.${name}`]}>
                        {(wiring) => (
                            <Input
                                {...wiring}
                                type='url'
                                dir='ltr'
                                placeholder={hint}
                                value={addresses[name] ?? ''}
                                maxLength={500}
                                onChange={(event) => setAddresses({ ...addresses, [name]: event.target.value })}
                            />
                        )}
                    </Field>
                ))}
            {kind === 'microsoft' && (
                <Field label={t('tenant.label')} help={t('tenant.text')}>
                    {({ id }) => (
                        <Select
                            id={id}
                            value={one ? 'one' : fields['tenant'] || 'common'}
                            options={[...audiences, 'one'].map((value) => ({ value, label: t(`tenant.${value}` as string) }))}
                            onChange={(value) => {
                                setOne(value === 'one');
                                setFields({ ...fields, tenant: value === 'one' ? '' : String(value) });
                                setLines(undefined);
                            }}
                        />
                    )}
                </Field>
            )}
            {kind === 'microsoft' && one && (
                <Field label={t('tenant.id')} help={t('tenant.id_text')} problem={wrong['fields.tenant']}>
                    {(wiring) => <Input {...wiring} dir='ltr' value={fields['tenant'] ?? ''} maxLength={200} autoComplete='off' onChange={(event) => setFields({ ...fields, tenant: event.target.value })} />}
                </Field>
            )}
            {kind !== 'steam' && (
                <>
                    <Field label={t('setup.client')} problem={wrong['client_id']}>
                        {(wiring) => <Input {...wiring} dir='ltr' value={client} maxLength={300} autoComplete='off' onChange={(event) => setClient(event.target.value)} />}
                    </Field>
                    <Field
                        label={t('setup.secret')}
                        help={provider?.has_secret ? t('setup.secret_kept') : secretMaybe(kind) ? t('setup.secret_maybe') : t('setup.secret_text')}
                        problem={wrong['client_secret']}
                    >
                        {(wiring) => (
                            <Input
                                {...wiring}
                                type='password'
                                dir='ltr'
                                value={secret}
                                autoComplete='new-password'
                                maxLength={1000}
                                onChange={(event) => setSecret(event.target.value)}
                            />
                        )}
                    </Field>
                </>
            )}
            <Field label={t('setup.label')} help={t('setup.label_text')} problem={wrong['label']}>
                {(wiring) => <Input {...wiring} value={label} maxLength={40} onChange={(event) => setLabel(event.target.value)} />}
            </Field>
            {takesPicture(kind) && <Picture kind={kind} value={mark} problem={wrong['mark']} onChange={setMark} />}
            {ownable(kind) && <Switch checked={own} onChange={setOwn} label={t(`setup.own_${kind}` as string)} />}
            {kind === 'oauth' && (
                <fieldset className='signin-fields signin:grid signin:gap-4 signin:sm:grid-cols-2'>
                    <legend className='signin:mb-2 signin:text-sm signin-quiet'>{t('field.about')}</legend>
                    {(['scopes', 'id', 'name', 'email', 'verified'] as const).map((name) => (
                        <Field key={name} label={t(`field.${name}` as string)} help={name === 'verified' ? t('field.verified_text') : undefined} problem={wrong[`fields.${name}`]}>
                            {(wiring) => <Input {...wiring} dir='ltr' value={fields[name] ?? ''} onChange={(event) => setFields({ ...fields, [name]: event.target.value })} />}
                        </Field>
                    ))}
                </fieldset>
            )}
            <Foot
                problem={problem}
                said={
                    <div aria-live='polite' className='signin-tried'>
                        {busy === 'check' && <p className='signin:text-sm signin-quiet'>{t('look.running')}</p>}
                        {lines && <Findings lines={lines} />}
                    </div>
                }
            >
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isSecondary isLoading={busy === 'check'} disabled={!redirect || busy === 'save'} onClick={() => void send('check')}>
                    {t('setup.check')}
                </Button>
                <Button type='submit' isLoading={busy === 'save'} disabled={!redirect || busy === 'check'}>
                    {t('setup.next')}
                </Button>
            </Foot>
        </form>
    );
}

const list = (text: string) => [...new Set(text.split(/[\s,;]+/).filter(Boolean))];

function Who({ provider, signup, onSaved, onBack }: { provider: Provider; signup: SignUp; onSaved: (provider: Provider) => void; onBack: () => void }) {
    const words = useWords();
    const { t } = words;
    const [rules, setRules] = useState<Rules>(provider.rules);
    const [domains, setDomains] = useState(provider.rules.domains.join('\n'));
    const [servers, setServers] = useState(provider.rules.servers.join('\n'));
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [problem, setProblem] = useState<string>();
    const form = useFirstWrong(wrong);
    const set = (change: Partial<Rules>) => setRules({ ...rules, ...change });
    const wrongIn = (name: string) => (Object.keys(wrong).some((key) => key.startsWith(`rules.${name}`)) ? t(`who.${name}_wrong` as string) : undefined);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setWrong({});
        setProblem(undefined);
        try {
            const body = { rules: { ...rules, domains: list(domains.toLowerCase()).map((one) => one.replace(/^@/, '')), servers: provider.kind === 'zrzur' ? list(servers.toUpperCase()) : [] } };
            onSaved((await http.patch<Provider>(`${admin}/providers/${provider.id}`, body, soon)).data);
        } catch (error) {
            const found = complaints(words, error);
            setWrong(found);
            if (!Object.keys(found).length) setProblem(explain(words, error));
            setBusy(false);
        }
    };

    return (
        <form onSubmit={(event) => void submit(event)} ref={form} noValidate className='signin-who signin:flex signin:flex-col signin:gap-5'>
            <p className='signin:text-sm signin-quiet'>{t('who.always')}</p>
            {vouches(provider.kind) ? (
                <div>
                    <Switch checked={rules.link_by_email} onChange={(link_by_email) => set({ link_by_email })} label={t('who.email')} description={t('who.email_text')} />
                    {rules.link_by_email && (
                        <Alert type='warning' className='signin-note signin-calm signin:mt-3'>
                            {t('who.email_risk')}
                        </Alert>
                    )}
                </div>
            ) : (
                provider.kind !== 'zrzur' && <p className='signin-why signin:text-sm'>{t(`who.email_${provider.kind}` as string)}</p>
            )}
            <Switch
                checked={rules.create}
                onChange={(create) => set({ create })}
                label={t('who.create')}
                description={t(vouches(provider.kind) ? 'who.create_text' : provider.kind === 'zrzur' ? 'who.create_zrzur' : 'who.create_code', { provider: names[provider.kind] })}
            />
            {rules.create && (
                <div className='signin-step signin:flex signin:flex-col signin:gap-4'>
                    <Alert type={signup === 'open' || signup === 'domains' ? 'info' : 'warning'} className='signin-note signin-calm signin-signup'>
                        {t(`who.signup_${signup === null ? 'none' : signup === 'invite' || signup === 'approval' ? 'first' : signup}` as string)}
                    </Alert>
                    <Field label={t('who.name')}>
                        {({ id }) => (
                            <Select
                                id={id}
                                // Steam gives no name.
                                value={provider.kind === 'steam' && rules.name === 'provider' ? 'neutral' : rules.name}
                                options={[
                                    ...(provider.kind === 'steam' ? [] : [{ value: 'provider', label: t('who.name_provider') }]),
                                    { value: 'email', label: t('who.name_email') },
                                    { value: 'neutral', label: t('who.name_neutral') },
                                ]}
                                onChange={(name) => set({ name: name as Rules['name'] })}
                            />
                        )}
                    </Field>
                </div>
            )}
            {provider.kind === 'zrzur' && (
                <Field label={t('who.servers')} help={t('who.servers_text')} problem={wrongIn('servers')}>
                    {(wiring) => <TextArea {...wiring} dir='ltr' rows={2} value={servers} onChange={(event) => setServers(event.target.value)} />}
                </Field>
            )}
            {(vouches(provider.kind) || rules.create || domains.trim() !== '') && (
                <Field label={t('who.domains')} help={t('who.domains_text')} problem={wrongIn('domains')}>
                    {(wiring) => <TextArea {...wiring} dir='ltr' rows={2} value={domains} placeholder='example.com' onChange={(event) => setDomains(event.target.value)} />}
                </Field>
            )}
            {((vouches(provider.kind) && domains.trim() !== '') || servers.trim() !== '') && (
                <div className='signin-step'>
                    <Switch checked={rules.again} onChange={(again) => set({ again })} label={t('who.again')} description={t('who.again_text')} />
                </div>
            )}
            <Foot problem={problem}>
                <Button isSecondary onClick={onBack}>
                    {t('setup.back')}
                </Button>
                <Button type='submit' isLoading={busy}>
                    {t('setup.next')}
                </Button>
            </Foot>
        </form>
    );
}

function Check({ provider, onChange, onBack, onClose }: { provider: Provider; onChange: (provider: Provider) => void; onBack: () => void; onClose: () => void }) {
    const words = useWords();
    const { t } = words;
    const [busy, setBusy] = useState(false);
    const [trying, setTrying] = useState(false);
    const [problem, setProblem] = useState<string>();
    const { data, error, isFetching, refetch } = useQuery({
        queryKey: ['signin', 'check', provider.id],
        queryFn: async () => (await http.post<{ lines: Finding[] }>(`${admin}/providers/${provider.id}/check`, {}, { timeout: 60000 })).data.lines,
        gcTime: 0,
        retry: false,
    });

    useEffect(() => {
        const again = (event: PageTransitionEvent) => event.persisted && setTrying(false);
        window.addEventListener('pageshow', again);

        return () => window.removeEventListener('pageshow', again);
    }, []);

    const change = async (body: Partial<Pick<Provider, 'enabled' | 'main'>>) => {
        setBusy(true);
        setProblem(undefined);
        try {
            onChange((await http.patch<Provider>(`${admin}/providers/${provider.id}`, body, soon)).data);
        } catch (reason) {
            setProblem(explain(words, reason));
        }
        setBusy(false);
    };

    const walk = async () => {
        setTrying(true);
        setProblem(undefined);
        try {
            await leave(`/test/${provider.slug}`);
        } catch (reason) {
            setProblem(explain(words, reason));
            setTrying(false);
        }
    };

    return (
        <div className='signin-check signin:flex signin:flex-col signin:gap-5'>
            <div aria-live='polite'>
                {isFetching ? (
                    <div className='signin:py-4'>
                        <Spinner centered />
                        <p className='signin:mt-2 signin:text-center signin:text-sm signin-quiet'>{t('look.running')}</p>
                    </div>
                ) : error ? (
                    <Alert type='danger' className='signin-note'>{explain(words, error)}</Alert>
                ) : (
                    <Findings lines={data ?? []} />
                )}
                <div className='signin:mt-3 signin:flex signin:flex-wrap signin:gap-2'>
                    <Button isSecondary size='small' className='signin:min-h-10' disabled={isFetching} onClick={() => void refetch()}>
                        {t('look.again')}
                    </Button>
                    <Button isSecondary size='small' className='signin:min-h-10' isLoading={trying} onClick={() => void walk()}>
                        {t('look.walk')}
                    </Button>
                </div>
                <p className='signin:mt-2 signin:text-sm signin-quiet'>{t('look.walk_text')}</p>
            </div>
            <Switch checked={provider.enabled} disabled={busy} onChange={(enabled) => void change({ enabled })} label={t('look.on')} description={t('look.on_text')} />
            <Switch checked={provider.main} disabled={busy || !provider.enabled} onChange={(main) => void change({ main })} label={t('look.main')} description={t('look.main_text')} />
            <Foot problem={problem}>
                <Button isSecondary onClick={onBack}>
                    {t('setup.back')}
                </Button>
                <Button onClick={onClose}>{t('look.done')}</Button>
            </Foot>
        </div>
    );
}
