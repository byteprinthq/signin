import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Alert, Button, Card, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, http, PageContentBlock, PageHeading, Select, Spinner, Switch, toast } from '@pterodactyl/sdk';
import Box, { Foot } from '../Box';
import { admin, cameBack, explain, forgetReturn, sentence, soon, type Overview, type Provider, type Tested } from '../api';
import Mark from '../Mark';
import { useWords } from '../words';
import People from './People';
import Setup from './Setup';

type Opened = { what: 'setup'; provider: Provider | null; step?: number } | { what: 'people'; provider: Provider | null } | { what: 'delete'; provider: Provider };

export default function Page() {
    const words = useWords();
    const { t, ready, dir } = words;
    const queries = useQueryClient();
    const [opened, setOpened] = useState<Opened>();
    const [tested, setTested] = useState<Tested>();
    const { data, error, refetch } = useQuery({ queryKey: ['signin', 'admin'], queryFn: async () => (await http.get<Overview>(admin)).data });
    const renew = () => queries.invalidateQueries({ queryKey: ['signin'] });

    useEffect(() => {
        if (!ready) return;
        void cameBack()?.then((state) => {
            forgetReturn();
            if (state.tested) setTested(state.tested);
            if (state.message) toast.error(sentence(words, state.message), { duration: 12000 });
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ready]);

    const [busy, setBusy] = useState(false);
    const set = async (what: { above: boolean } | { passkeys: boolean }) => {
        setBusy(true);
        try {
            await http.patch(`${admin}/options`, what, soon);
            await renew();
        } catch (reason) {
            toast.error(explain(words, reason));
        }
        setBusy(false);
    };

    const close = () => {
        setOpened(undefined);
        void renew();
    };
    const add = <Button onClick={() => setOpened({ what: 'setup', provider: null })}>{t('admin.add')}</Button>;
    const needsMail = data?.providers.some((one) => one.enabled && one.rules.create);

    return (
        <PageContentBlock title={t('admin.title')}>
            <div dir={dir} className='signin-admin signin:flex signin:flex-col signin:gap-4'>
                <PageHeading title={t('admin.title')} description={t('admin.about')} actions={data?.providers.length ? add : undefined} />
                {error ? (
                    <Card>
                        <div className='signin:flex signin:flex-wrap signin:items-center signin:justify-between signin:gap-3'>
                            <p>{explain(words, error)}</p>
                            <Button isSecondary onClick={() => void refetch()}>
                                {t('again')}
                            </Button>
                        </div>
                    </Card>
                ) : !data || !ready ? (
                    <Spinner centered />
                ) : (
                    <>
                        {data.found && <Found onDone={() => void renew()} />}
                        {!data.providers.length ? (
                            <Card>
                                <Empty>
                                    <EmptyHeader>
                                        <EmptyTitle>{t('admin.empty')}</EmptyTitle>
                                        <EmptyDescription>{t('admin.empty_text')}</EmptyDescription>
                                    </EmptyHeader>
                                    <EmptyContent>{add}</EmptyContent>
                                </Empty>
                            </Card>
                        ) : (
                            <>
                                {!data.mail && needsMail && <Alert type='warning' className='signin-note signin-calm'>{t('admin.no_mail')}</Alert>}
                                {data.privateOrigins.length > 0 && <Alert type='warning' className='signin-note signin-calm'>{t('admin.private', { addresses: data.privateOrigins.join(', ') })}</Alert>}
                                <Card>
                                    <ul className='signin-providers signin:divide-y signin:divide-border'>
                                        {data.providers.map((provider) => (
                                            <li key={provider.id} className='signin-provider signin:flex signin:flex-wrap signin:items-center signin:gap-3 signin:py-3'>
                                                <Mark kind={provider.kind} own={provider.mark} />
                                                <div className='signin:min-w-0 signin:flex-1 signin:basis-48'>
                                                    <p className='signin:font-medium signin:wrap-anywhere'>{provider.label}</p>
                                                    <p className='signin:flex signin:flex-wrap signin:items-center signin:gap-x-3 signin:text-sm signin-quiet signin:tabular-nums'>
                                                        <span className='signin:inline-flex signin:items-center signin:gap-1.5'>
                                                            <span className='signin-dot signin:size-2 signin:rounded-full' style={{ background: provider.enabled ? 'var(--success)' : 'var(--muted-foreground)' }} aria-hidden />
                                                            {t(provider.main ? 'admin.is_main' : provider.enabled ? 'admin.is_on' : 'admin.is_off')}
                                                        </span>
                                                        <span>{t('admin.people', { count: provider.people })}</span>
                                                    </p>
                                                    {provider.last_problem && (
                                                        <p className='signin-last-problem signin:mt-1 signin:text-sm signin:wrap-anywhere'>
                                                            {t('admin.last_problem', { when: words.ago(provider.last_problem.at) })} {sentence(words, provider.last_problem)}
                                                        </p>
                                                    )}
                                                </div>
                                                <div className='signin:flex signin:flex-wrap signin:gap-2'>
                                                    {provider.people + provider.gone > 0 && (
                                                        <Button isSecondary size='small' className='signin:min-h-10' onClick={() => setOpened({ what: 'people', provider })}>
                                                            {t('admin.show_people')}
                                                        </Button>
                                                    )}
                                                    <Button isSecondary size='small' className='signin:min-h-10' aria-label={t('admin.delete_one', { provider: provider.label })} onClick={() => setOpened({ what: 'delete', provider })}>
                                                        {t('admin.delete')}
                                                    </Button>
                                                    <Button size='small' className='signin:min-h-10' aria-label={t('admin.edit_one', { provider: provider.label })} onClick={() => setOpened({ what: 'setup', provider, step: provider.enabled ? 1 : 3 })}>
                                                        {t('admin.edit')}
                                                    </Button>
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </Card>
                            </>
                        )}
                        <Card className='signin-passkeys'>
                            <Switch
                                checked={data.passkeys.on}
                                disabled={busy || !data.passkeys.possible}
                                onChange={(passkeys) => void set({ passkeys })}
                                label={t('admin.passkeys')}
                                description={t(data.passkeys.possible ? 'admin.passkeys_text' : 'problem.passkeys_need', { address: data.home })}
                            />
                            {data.passkeys.people > 0 && (
                                <div className='signin:mt-3 signin:flex signin:flex-wrap signin:items-center signin:justify-between signin:gap-3'>
                                    <span className='signin:text-sm signin:tabular-nums signin-quiet'>{t('admin.passkeys_people', { count: data.passkeys.people })}</span>
                                    <Button isSecondary size='small' className='signin:min-h-10' onClick={() => setOpened({ what: 'people', provider: null })}>
                                        {t('admin.show_people')}
                                    </Button>
                                </div>
                            )}
                        </Card>
                        {(data.providers.length > 0 || data.passkeys.on) && (
                            <Card className='signin-place'>
                                <div className='signin:flex signin:flex-wrap signin:items-center signin:justify-between signin:gap-3'>
                                    <label htmlFor='signin-place' className='signin:min-w-0 signin:flex-1 signin:basis-56'>
                                        <span className='signin:block signin:font-medium'>{t('admin.place')}</span>
                                        <span className='signin:text-sm signin-quiet'>{t('admin.place_text')}</span>
                                    </label>
                                    <div className='signin:w-full signin:sm:w-60'>
                                        <Select
                                            id='signin-place'
                                            value={data.above ? 'above' : 'below'}
                                            options={[
                                                { value: 'below', label: t('admin.below') },
                                                { value: 'above', label: t('admin.above') },
                                            ]}
                                            onChange={(value) => void set({ above: value === 'above' })}
                                        />
                                    </div>
                                </div>
                            </Card>
                        )}
                    </>
                )}
            </div>
            {opened?.what === 'setup' && data && <Setup signup={data.signup} start={opened.provider} step={opened.step} onClose={close} />}
            {opened?.what === 'people' && <People provider={opened.provider} onClose={close} />}
            {opened?.what === 'delete' && <Delete provider={opened.provider} onClose={close} />}
            {tested && <Result tested={tested} onClose={() => setTested(undefined)} />}
        </PageContentBlock>
    );
}

/** Providers of an earlier install. Nobody comes in through them before the owner has said something. */
function Found({ onDone }: { onDone: () => void }) {
    const words = useWords();
    const { t } = words;
    const [sure, setSure] = useState(false);
    const [problem, setProblem] = useState<string>();

    const say = async (keep: boolean) => {
        if (!keep && !sure) return setSure(true);
        try {
            await http.post(`${admin}/found`, { keep }, soon);
            onDone();
        } catch (error) {
            setProblem(explain(words, error));
        }
    };

    return (
        <Alert type='warning' className='signin-note signin-calm signin-found-old'>
            <p>{problem ?? t('admin.found')}</p>
            <div className='signin:mt-3 signin:flex signin:flex-wrap signin:gap-2'>
                <Button isSecondary size='small' className='signin:min-h-10' onClick={() => void say(true)}>
                    {t('admin.found_keep')}
                </Button>
                <Button isSecondary={!sure} color={sure ? 'red' : 'primary'} size='small' className={sure ? 'signin-red' : undefined} onClick={() => void say(false)} onBlur={() => setSure(false)}>
                    {t(sure ? 'admin.found_sure' : 'admin.found_delete')}
                </Button>
            </div>
        </Alert>
    );
}

function Delete({ provider, onClose }: { provider: Provider; onClose: () => void }) {
    const words = useWords();
    const { t } = words;
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string>();

    const remove = async () => {
        setBusy(true);
        setProblem(undefined);
        try {
            await http.delete(`${admin}/providers/${provider.id}`, soon);
            toast.success(t('admin.deleted', { provider: provider.label }));
            onClose();
        } catch (error) {
            setProblem(explain(words, error));
            setBusy(false);
        }
    };

    return (
        <Box open onClose={onClose} title={t('admin.delete_title', { provider: provider.label })} description={t(provider.people ? 'admin.delete_people' : 'admin.delete_nobody', { count: provider.people })}>
            <Foot problem={problem}>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button color='red' className='signin-red' isLoading={busy} onClick={() => void remove()}>
                    {t('admin.delete')}
                </Button>
            </Foot>
        </Box>
    );
}

/** What the provider said about the owner, after the owner tried the way themself. */
function Result({ tested, onClose }: { tested: Tested; onClose: () => void }) {
    const { t } = useWords();
    const rows: [string, string][] = [
        [t('result.id'), tested.id],
        [t('result.name'), tested.name || t('result.nothing')],
        [t('result.username'), tested.username || t('result.nothing')],
        [t('result.email'), tested.email ? `${tested.email} (${t(tested.verified ? 'result.verified' : 'result.unverified')})` : t('result.nothing')],
        ...(tested.servers === null ? [] : [[t('result.servers'), String(tested.servers)] as [string, string]]),
    ];

    return (
        <Box open onClose={onClose} title={t('result.title')} description={t('result.text')}>
            <dl className='signin-result signin:mt-4 signin:divide-y signin:divide-border signin:text-sm'>
                {rows.map(([name, value]) => (
                    <div key={name} className='signin:flex signin:flex-wrap signin:justify-between signin:gap-x-4 signin:py-2'>
                        <dt className='signin-quiet'>{name}</dt>
                        <dd className='signin:wrap-anywhere signin:tabular-nums'>
                            <bdi>{value}</bdi>
                        </dd>
                    </div>
                ))}
            </dl>
            <Foot>
                <Button onClick={onClose}>{t('close')}</Button>
            </Foot>
        </Box>
    );
}
