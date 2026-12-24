import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Alert, Button, Card, http, Input, useOpenLoginCheckpoint } from '@pterodactyl/sdk';
import { complaints, explain, open, problemOf, soon, type State } from './api';
import Field from './Field';
import { useWords } from './words';

type Person = NonNullable<State['person']>;
type Name = 'email' | 'code' | 'password';

/** Where a refusal belongs. Everything else stands above the button. */
const places: Record<string, Name> = { code_wrong: 'code', need_password: 'password', wrong_password: 'password', domain_missing: 'email', signup_blocked: 'email' };

/**
 * Somebody the provider knows and this panel does not know yet. New people without a confirmed address give one and enter a code.
 * People whose address belongs to an account here see what would be linked, and prove that both the address and the account are theirs.
 */
export default function NewPerson({ person, onLeave }: { person: Person; onLeave: () => void }) {
    const words = useWords();
    const { t } = words;
    const checkpoint = useOpenLoginCheckpoint();
    const form = useRef<HTMLFormElement>(null);
    const [values, setValues] = useState<Record<Name, string>>({ email: person.email, code: '', password: '' });
    const [sent, setSent] = useState(person.sent);
    const [again, setAgain] = useState(false);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<Partial<Record<Name, string>>>({});
    const [problem, setProblem] = useState<string>();
    const set = (name: Name) => (event: { target: { value: string } }) => setValues({ ...values, [name]: event.target.value });
    const asked: Name[] = person.link ? (person.needs ? ['code', 'password'] : []) : [sent ? 'code' : 'email'];

    useEffect(() => (form.current?.querySelector('input') ?? form.current?.querySelector<HTMLElement>('[type=submit]'))?.focus(), [sent]);
    useEffect(() => form.current?.querySelector<HTMLElement>('[aria-invalid=true]')?.focus(), [wrong]);

    const run = async (work: () => Promise<void>) => {
        setBusy(true);
        setWrong({});
        setAgain(false);
        setProblem(undefined);
        try {
            await work();
        } catch (error) {
            const why = problemOf(error) ?? '';
            const place = places[why];
            const found = complaints(words, error)['email'];
            if (why === 'code_old' && !person.link) setSent(false);
            if (why === 'code_old' || why === 'code_wrong') setValues((old) => ({ ...old, code: '' }));
            if (found) setWrong({ email: found });
            else if (place && asked.includes(place)) setWrong({ [place]: explain(words, error) });
            else setProblem(explain(words, error));
        }
        setBusy(false);
    };

    // The letter may take the panel's mail server a while.
    const send = (repeat: boolean) =>
        run(async () => {
            await http.post(`${open}/person/email`, { email: values.email }, soon);
            setValues((old) => ({ ...old, code: '' }));
            setSent(true);
            setAgain(repeat);
        });

    const enter = () =>
        run(async () => {
            const { data } = await http.post<{ complete: boolean; path: string }>(`${open}/person/code`, { code: values.code, password: values.password }, { timeout: 20000 });
            if (data.complete) {
                window.location.assign(data.path);
                await new Promise(() => {});
            }
            const state = (await http.get<State>(`${open}/state`, soon)).data;
            if (state.checkpoint) await checkpoint(state.checkpoint);
        });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (busy) return;
        const found: Partial<Record<Name, string>> = {};
        for (const name of asked) if (!values[name].trim()) found[name] = t('wrong.needed');
        if (asked.includes('code') && !found.code && values.code.replace(/\D/g, '').length !== 6) found.code = t('wrong.digits');
        setProblem(undefined);
        if (Object.keys(found).length) return setWrong(found);
        void (asked.includes('email') ? send(false) : enter());
    };

    const leave = () => {
        void http.delete(`${open}/person`).catch(() => {});
        onLeave();
    };

    const names = { name: person.name, provider: person.provider, email: values.email };

    return (
        <Card className='signin-new'>
            <form ref={form} noValidate onSubmit={submit} className='signin:flex signin:flex-col signin:gap-4'>
                <div>
                    <h2 className='signin:text-lg signin:font-medium signin:wrap-anywhere'>{t(person.link ? 'new.link_title' : 'new.title', names)}</h2>
                    <p className='signin:mt-1 signin:text-sm signin-quiet signin:wrap-anywhere'>
                        {t(person.link ? (person.needs ? 'new.link_needs' : 'new.link_ready') : sent ? 'new.sent' : 'new.text', names)}
                    </p>
                </div>
                {asked.includes('email') && (
                    <Field label={t('new.email')} help={person.domains.length > 0 ? t('new.domains', { domains: person.domains.join(', ') }) : undefined} problem={wrong.email}>
                        {(wiring) => <Input {...wiring} type='email' value={values.email} onChange={set('email')} autoComplete='email' maxLength={191} dir='ltr' />}
                    </Field>
                )}
                {asked.includes('code') && (
                    <Field label={t('new.code')} problem={wrong.code}>
                        {(wiring) => (
                            <Input
                                {...wiring}
                                value={values.code}
                                onChange={set('code')}
                                inputMode='numeric'
                                autoComplete='one-time-code'
                                maxLength={12}
                                dir='ltr'
                                className='signin:text-center signin:text-lg signin:tracking-[0.3em] signin:tabular-nums'
                            />
                        )}
                    </Field>
                )}
                {asked.includes('password') && (
                    <Field label={t('new.password')} help={t('new.link_unknown', names)} problem={wrong.password}>
                        {(wiring) => <Input {...wiring} type='password' value={values.password} onChange={set('password')} autoComplete='current-password' />}
                    </Field>
                )}
                {again && (
                    <p role='status' className='signin:text-sm'>
                        {t('new.resent')}
                    </p>
                )}
                {problem && (
                    <Alert type='danger' className='signin-note'>
                        {problem}
                    </Alert>
                )}
                <Button type='submit' size='xlarge' isLoading={busy}>
                    {t(person.link ? 'new.link_go' : sent ? 'new.enter' : 'new.send')}
                </Button>
                <div className='signin:flex signin:flex-wrap signin:gap-2'>
                    {asked.includes('code') && (
                        <Button isSecondary disabled={busy} onClick={() => void send(true)} className='signin:min-h-10'>
                            {t('new.again')}
                        </Button>
                    )}
                    {sent && !person.link && (
                        <Button isSecondary disabled={busy} onClick={() => setSent(false)} className='signin:min-h-10'>
                            {t('new.other')}
                        </Button>
                    )}
                    <Button isSecondary disabled={busy} onClick={leave} className='signin:min-h-10'>
                        {t('new.leave')}
                    </Button>
                </div>
            </form>
        </Card>
    );
}
