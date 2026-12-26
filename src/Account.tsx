import { useEffect, useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Alert, Button, Card, http, Input, Spinner, toast } from '@pterodactyl/sdk';
import Box, { Foot } from './Box';
import { cameBack, explain, forgetReturn, leave, open, problemOf, sentence, soon } from './api';
import Field, { useFirstWrong } from './Field';
import Mark, { PasskeyMark } from './Mark';
import { add, canPasskey, refusal, thisDevice } from './passkey';
import type { Door } from './shown';
import { useWords } from './words';

interface Linked extends Door {
    id: number;
    on: boolean;
    name: string;
    since: string;
    used: string | null;
}

interface Passkey {
    id: number;
    name: string;
    /** The maker of the device has a copy, so it is on the person's other devices too. */
    copied: boolean;
    /** False when the panel had another address when it was made. */
    works: boolean;
    since: string;
    used: string | null;
}

interface Mine {
    links: Linked[];
    more: Door[];
    passkeys: { on: boolean; mine: Passkey[] };
    /** Zrzur Bot is here too, and knows people by the same link. */
    bot: boolean;
    password: boolean;
    fresh: boolean;
    changed: boolean;
}

type Task = { do: 'link'; door: Door } | { do: 'unlink'; door: Linked } | { do: 'unlink_all' } | { do: 'passkey_add' } | { do: 'passkey_delete'; passkey: Passkey };

const useMine = () => useQuery({ queryKey: ['signin', 'account'], queryFn: async () => (await http.get<Mine>(`${open}/account`)).data });

const closed = 'signin-connect-closed';

/** Above the account page: Zrzur can be connected here. One line, and whoever closes it is not asked again. */
export function Connect() {
    const { t, ready, dir } = useWords();
    const queries = useQueryClient();
    const [shut, setShut] = useState(() => localStorage.getItem(closed) !== null);
    const [asked, setAsked] = useState(false);
    const { data } = useMine();
    const door = data?.more.find((one) => one.kind === 'zrzur');
    if (!ready || shut || !data || !door || data.links.some((one) => one.kind === 'zrzur')) return null;

    return (
        <Card className='signin-account signin-connect signin:mb-6'>
            <div dir={dir} className='signin-box signin:flex signin:flex-wrap signin:items-center signin:gap-3'>
                <Mark kind='zrzur' />
                <p className='signin:min-w-0 signin:flex-1 signin:basis-64 signin:text-sm'>{t(data.bot ? 'account.zrzur_bot' : 'account.zrzur_only')}</p>
                <div className='signin:flex signin:flex-wrap signin:gap-2'>
                    <Button
                        isSecondary
                        onClick={() => {
                            localStorage.setItem(closed, '1');
                            setShut(true);
                        }}
                    >
                        {t('account.later')}
                    </Button>
                    <Button onClick={() => setAsked(true)}>{t('account.connect', { provider: door.label })}</Button>
                </div>
            </div>
            {asked && (
                <Confirm
                    task={{ do: 'link', door }}
                    fresh={data.fresh}
                    hasPassword={data.password}
                    bot={data.bot}
                    onClose={() => setAsked(false)}
                    onDone={() => {
                        setAsked(false);
                        void queries.invalidateQueries({ queryKey: ['signin', 'account'] });
                    }}
                />
            )}
        </Card>
    );
}

export default function Account() {
    const words = useWords();
    const { t, ready, dir } = words;
    const queries = useQueryClient();
    const [task, setTask] = useState<Task>();
    const [mailed, setMailed] = useState(false);
    const { data, error, refetch } = useMine();

    useEffect(() => {
        if (!ready) return;
        void cameBack()?.then(({ message }) => {
            forgetReturn();
            if (message) toast[message.tone === 'good' ? 'success' : 'error'](sentence(words, message));
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ready]);

    if (!ready || (data && !data.links.length && !data.more.length && !data.passkeys.on && !data.passkeys.mine.length)) return null;

    const keep = async () => {
        try {
            await http.post(`${open}/account/keep`, {}, soon);
            await refetch();
        } catch (reason) {
            toast.error(explain(words, reason));
        }
    };

    const sendPassword = async () => {
        try {
            const { data: answer } = await http.post<{ email: string }>(`${open}/account/password`, {}, soon);
            setMailed(true);
            toast.success(t('account.mailed', { email: answer.email }));
        } catch (reason) {
            toast.error(explain(words, reason));
        }
    };

    return (
        <Card title={<span dir={dir} className='signin-turn'>{t('account.title')}</span>} className='signin-account signin:mb-10'>
            <div dir={dir} className='signin-box'>
            {error ? (
                <div className='signin:flex signin:flex-wrap signin:items-center signin:justify-between signin:gap-3'>
                    <p>{explain(words, error)}</p>
                    <Button isSecondary onClick={() => void refetch()}>
                        {t('again')}
                    </Button>
                </div>
            ) : !data ? (
                <Spinner centered />
            ) : (
                <>
                    <p className='signin:text-sm signin-quiet'>{t('account.about')}</p>
                    {!data.password && (
                        <Alert type='info' className='signin-note signin-no-password signin:mt-4'>
                            <div className='signin:flex signin:flex-wrap signin:items-center signin:justify-between signin:gap-3'>
                                <span>{t('account.no_password')}</span>
                                <Button isSecondary size='small' disabled={mailed} onClick={() => void sendPassword()} className='signin:min-h-10'>
                                    {t('account.set_password')}
                                </Button>
                            </div>
                        </Alert>
                    )}
                    {data.changed && (
                        <Alert type='warning' className='signin-note signin-calm signin-changed signin:mt-4'>
                            <p>{t('account.changed')}</p>
                            <div className='signin:mt-3 signin:flex signin:flex-wrap signin:gap-2'>
                                <Button isSecondary size='small' className='signin:min-h-10' onClick={() => void keep()}>
                                    {t('account.keep')}
                                </Button>
                                <Button size='small' className='signin:min-h-10' onClick={() => setTask({ do: 'unlink_all' })}>
                                    {t('account.unlink_all')}
                                </Button>
                            </div>
                        </Alert>
                    )}
                    <ul className='signin-ways signin:mt-2 signin:divide-y signin:divide-border'>
                        {[...data.links, ...data.more].map((door) => {
                            const linked = 'id' in door ? (door as Linked) : null;

                            return (
                                <li key={door.slug} className='signin-way signin:flex signin:min-h-16 signin:items-center signin:gap-3 signin:py-3'>
                                    <Mark kind={door.kind} own={door.mark} />
                                    <div className='signin:min-w-0 signin:flex-1'>
                                        <p className='signin:truncate signin:font-medium'>{door.label}</p>
                                        <p className='signin:text-sm signin:wrap-anywhere signin-quiet'>
                                            {!linked
                                                ? t(door.kind !== 'zrzur' ? 'account.not_linked' : data.bot ? 'account.zrzur_bot' : 'account.zrzur_only')
                                                : `${t('account.as', { name: linked.name })} ${!linked.on ? t('account.off') : linked.used ? t('account.used', { when: words.ago(linked.used) }) : t('account.unused')}`}
                                        </p>
                                    </div>
                                    <Button
                                        isSecondary
                                        size='small'
                                        className='signin:min-h-10 signin:shrink-0'
                                        aria-label={t(linked ? 'account.unlink_from' : door.kind === 'zrzur' ? 'account.connect' : 'account.link_to', { provider: door.label })}
                                        onClick={() => setTask(linked ? { do: 'unlink', door: linked } : { do: 'link', door })}
                                    >
                                        {linked ? t('account.unlink') : door.kind === 'zrzur' ? t('account.connect', { provider: door.label }) : t('account.link')}
                                    </Button>
                                </li>
                            );
                        })}
                        {data.passkeys.mine.map((passkey) => (
                            <li key={`passkey-${passkey.id}`} className='signin-way signin-way-passkey signin:flex signin:min-h-16 signin:items-center signin:gap-3 signin:py-3'>
                                <PasskeyMark />
                                <div className='signin:min-w-0 signin:flex-1'>
                                    <p className='signin:truncate signin:font-medium'>
                                        <bdi>{passkey.name}</bdi>
                                    </p>
                                    <p className='signin:text-sm signin:wrap-anywhere signin-quiet'>
                                        {t(!passkey.works ? 'account.passkey_moved' : passkey.copied ? 'account.passkey_copied' : 'account.passkey_here')}{' '}
                                        {!passkey.works ? '' : !data.passkeys.on ? t('account.off') : passkey.used ? t('account.used', { when: words.ago(passkey.used) }) : t('account.unused')}
                                    </p>
                                </div>
                                <Button isSecondary size='small' className='signin:min-h-10 signin:shrink-0' aria-label={t('account.passkey_delete_one', { name: passkey.name })} onClick={() => setTask({ do: 'passkey_delete', passkey })}>
                                    {t('account.passkey_delete')}
                                </Button>
                            </li>
                        ))}
                        {data.passkeys.on && (
                            <li className='signin-way signin-way-passkey signin:flex signin:min-h-16 signin:items-center signin:gap-3 signin:py-3'>
                                <PasskeyMark />
                                <div className='signin:min-w-0 signin:flex-1'>
                                    <p className='signin:font-medium'>{t('account.passkey')}</p>
                                    <p className='signin:text-sm signin-quiet'>{t(canPasskey() ? 'account.passkey_about' : 'account.passkey_cannot')}</p>
                                </div>
                                {canPasskey() && (
                                    <Button isSecondary size='small' className='signin:min-h-10 signin:shrink-0' aria-label={t('account.passkey_add')} onClick={() => setTask({ do: 'passkey_add' })}>
                                        {t('account.add')}
                                    </Button>
                                )}
                            </li>
                        )}
                    </ul>
                </>
            )}
            {task && data && (
                <Confirm
                    key={task.do}
                    task={task}
                    fresh={data.fresh}
                    hasPassword={data.password}
                    bot={data.bot}
                    onClose={() => setTask(undefined)}
                    onDone={() => {
                        setTask(undefined);
                        if (task.do === 'unlink') toast.success(t('account.unlinked', { provider: task.door.label }));
                        if (task.do === 'passkey_add') toast.success(t('account.passkey_added'));
                        if (task.do === 'passkey_delete') toast.success(t('account.passkey_deleted', { name: task.passkey.name }));
                        void queries.invalidateQueries({ queryKey: ['signin', 'account'] });
                    }}
                />
            )}
            </div>
        </Card>
    );
}

/** The panel's password first, because this changes who can get into the account. */
function Confirm({ task, fresh, hasPassword, bot, onClose, onDone }: { task: Task; fresh: boolean; hasPassword: boolean; bot: boolean; onClose: () => void; onDone: () => void }) {
    const words = useWords();
    const { t } = words;
    const [password, setPassword] = useState('');
    const [ask, setAsk] = useState(!fresh);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<{ password?: string }>({});
    const [problem, setProblem] = useState<string>();
    const form = useFirstWrong(wrong);
    const door = 'door' in task ? task.door : null;
    const names = { provider: door?.label ?? '', name: task.do === 'passkey_delete' ? task.passkey.name : '' };
    const [name, setName] = useState(thisDevice);
    const gives = task.do === 'link' || task.do === 'passkey_add';
    // The title says what the button said.
    const title = task.do === 'link' && door?.kind === 'zrzur' ? t('account.connect', names) : t(`account.${task.do}_title` as string, names);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (busy) return;
        setProblem(undefined);
        setWrong(ask && !password ? { password: t('wrong.needed') } : {});
        if (ask && !password) return;
        setBusy(true);
        const body = ask ? { password } : {};
        try {
            if (task.do === 'link') await leave(`/account/link/${task.door.slug}`, body);
            else if (task.do === 'passkey_add') await add(name.trim(), body);
            else if (task.do === 'passkey_delete') await http.delete(`${open}/account/passkeys/${task.passkey.id}`, { data: body, ...soon });
            else await http.delete(`${open}/account/links${task.do === 'unlink' ? `/${task.door.id}` : ''}`, { data: body, ...soon });
            onDone();
        } catch (error) {
            const why = problemOf(error);
            const refused = refusal(error);
            if (why === 'need_password') setAsk(true);
            if (why === 'need_password' || why === 'wrong_password') setWrong({ password: explain(words, error) });
            else setProblem(refused ? t(refused === 'passkey.nothing' ? 'account.passkey_none' : refused) : explain(words, error));
            setBusy(false);
        }
    };

    return (
        <Box open onClose={onClose} title={title} description={t(`account.${task.do}_text` as string, names)}>
            <form ref={form} noValidate onSubmit={(event) => void submit(event)} className='signin-confirm'>
                {bot && door?.kind === 'zrzur' && <p className='signin:mt-3 signin:text-sm'>{t(task.do === 'link' ? 'account.zrzur_starts' : 'account.zrzur_stops')}</p>}
                {task.do === 'passkey_add' && (
                    <div className='signin:mt-4'>
                        <Field label={t('account.passkey_name')} help={t('account.passkey_name_text')}>
                            {(wiring) => <Input {...wiring} value={name} maxLength={60} autoComplete='off' onChange={(event) => setName(event.target.value)} autoFocus={!ask} />}
                        </Field>
                    </div>
                )}
                {ask && (
                    <div className='signin:mt-4'>
                        <Field label={t('account.password')} help={hasPassword ? undefined : t('account.come_again')} problem={wrong.password}>
                            {(wiring) => <Input {...wiring} type='password' value={password} onChange={(event) => setPassword(event.target.value)} autoComplete='current-password' autoFocus />}
                        </Field>
                    </div>
                )}
                <Foot problem={problem}>
                    <Button isSecondary onClick={onClose}>
                        {t('cancel')}
                    </Button>
                    <Button type='submit' color={gives ? 'primary' : 'red'} isLoading={busy} className={gives ? undefined : 'signin-red'}>
                        {t(task.do === 'link' ? 'account.link_go' : `account.${task.do}`, names)}
                    </Button>
                </Foot>
            </form>
        </Box>
    );
}
