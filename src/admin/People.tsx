import { useState } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, http, Input, Spinner, useDebouncedCallback } from '@pterodactyl/sdk';
import Box, { Foot } from '../Box';
import { admin, explain, soon, type Provider } from '../api';
import { useWords } from '../words';

interface Person {
    id: number;
    name: string;
    username: string;
    used: string | null;
    only: boolean;
}

interface Gone {
    id: number;
    name: string;
    why: 'unlinked' | 'deleted';
    since: string;
}

export default function People({ provider, onClose }: { provider: Provider; onClose: () => void }) {
    const words = useWords();
    const { t } = words;
    const queries = useQueryClient();
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [sure, setSure] = useState<number>();
    const [problem, setProblem] = useState<string>();
    const look = useDebouncedCallback((text: string) => {
        setSearch(text);
        setPage(1);
    }, 300);
    const key = ['signin', 'people', provider.id];
    const { data, error } = useQuery({
        queryKey: [...key, search, page],
        queryFn: async () => (await http.get<{ total: number; pages: number; people: Person[] }>(`${admin}/providers/${provider.id}/people`, { params: { search, page } })).data,
        placeholderData: keepPreviousData,
    });
    const { data: gone } = useQuery({ queryKey: [...key, 'gone'], queryFn: async () => (await http.get<{ gone: Gone[] }>(`${admin}/providers/${provider.id}/gone`)).data.gone });

    const unlink = async (person: Person) => {
        if (sure !== person.id) return setSure(person.id);
        await run(`links/${person.id}`);
    };

    const run = async (path: string) => {
        setProblem(undefined);
        try {
            await http.delete(`${admin}/${path}`, soon);
            await queries.invalidateQueries({ queryKey: key });
        } catch (reason) {
            setProblem(explain(words, reason));
        }
    };

    return (
        <Box open onClose={onClose} title={t('people.title', { provider: provider.label })}>
            <div className='signin-people signin:mt-2 signin:flex signin:flex-col signin:gap-3'>
                <Input type='search' aria-label={t('people.search')} placeholder={t('people.search')} onChange={(event) => look(event.target.value)} />
                {error ? (
                    <p>{explain(words, error)}</p>
                ) : !data ? (
                    <Spinner centered />
                ) : !data.people.length ? (
                    <p className='signin:text-sm signin-quiet'>{t('people.none')}</p>
                ) : (
                    <ul className='signin:divide-y signin:divide-border'>
                        {data.people.map((person) => (
                            <li key={person.id} className='signin:flex signin:items-center signin:gap-3 signin:py-2'>
                                <div className='signin:min-w-0 signin:flex-1'>
                                    <p className='signin:truncate signin:font-medium'>{person.username}</p>
                                    <p className='signin:truncate signin:text-sm signin-quiet'>
                                        {t('account.as', { name: person.name })} {person.used ? t('account.used', { when: words.ago(person.used) }) : t('account.unused')}
                                    </p>
                                    {sure === person.id && person.only && <p className='signin:text-sm'>{t('people.only')}</p>}
                                </div>
                                <Button isSecondary={sure !== person.id} color={sure === person.id ? 'red' : 'primary'} size='small' className={sure === person.id ? 'signin-red' : undefined} onClick={() => void unlink(person)} onBlur={() => setSure(undefined)}>
                                    {t(sure === person.id ? 'people.sure' : 'account.unlink')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
                {gone && gone.length > 0 && (
                    <section className='signin-gone'>
                        <h3 className='signin:text-sm signin:font-medium'>{t('people.gone')}</h3>
                        <p className='signin:text-sm signin-quiet'>{t('people.gone_text')}</p>
                        <ul className='signin:divide-y signin:divide-border'>
                            {gone.map((one) => (
                                <li key={one.id} className='signin:flex signin:items-center signin:gap-3 signin:py-2'>
                                    <div className='signin:min-w-0 signin:flex-1'>
                                        <p className='signin:truncate signin:font-medium'>
                                            <bdi>{one.name}</bdi>
                                        </p>
                                        <p className='signin:text-sm signin-quiet'>{t(`people.gone_${one.why}` as string, { when: words.ago(one.since) })}</p>
                                    </div>
                                    <Button isSecondary size='small' className='signin:min-h-10' aria-label={t('people.release_one', { name: one.name })} onClick={() => void run(`gone/${one.id}`)}>
                                        {t('people.release')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
            <Foot problem={problem}>
                {data && data.pages > 1 && (
                    <>
                        <Button isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>
                            {t('people.before')}
                        </Button>
                        <Button isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                            {t('people.next')}
                        </Button>
                    </>
                )}
                <Button onClick={onClose}>{t('close')}</Button>
            </Foot>
        </Box>
    );
}
