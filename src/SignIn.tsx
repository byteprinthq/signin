import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Button, Card, Spinner, useOpenLoginCheckpoint } from '@pterodactyl/sdk';
import { cameBack, explain, forgetReturn, leave, sentence, type State } from './api';
import Mark from './Mark';
import NewPerson from './NewPerson';
import { shown, type Door } from './shown';
import { useWords } from './words';

const redirect = () => new URLSearchParams(window.location.search).get('redirect') ?? '/';

function Doors({ doors, first = false }: { doors: Door[]; first?: boolean }) {
    const words = useWords();
    const [going, setGoing] = useState<string>();
    const [problem, setProblem] = useState<string>();

    const go = async (slug: string) => {
        setGoing(slug);
        setProblem(undefined);
        try {
            await leave(`/go/${slug}`, { redirect: redirect() });
        } catch (error) {
            setProblem(explain(words, error));
            setGoing(undefined);
        }
    };

    // Somebody who presses "back" at the provider gets this page as it was left, with a button that still turns.
    useEffect(() => {
        const again = (event: PageTransitionEvent) => event.persisted && setGoing(undefined);
        window.addEventListener('pageshow', again);

        return () => window.removeEventListener('pageshow', again);
    }, []);

    return (
        <div className='signin-doors signin:flex signin:flex-col signin:gap-2'>
            {doors.map((door) => (
                <Button
                    key={door.slug}
                    size='xlarge'
                    isSecondary
                    isLoading={going === door.slug}
                    disabled={going !== undefined}
                    onClick={() => void go(door.slug)}
                    className={`signin-door signin-door-${door.kind} ${first && door.main ? 'signin-door-main' : ''} signin:min-h-10 signin:w-full`}
                >
                    <span className='signin:flex signin:items-center signin:gap-3'>
                        <Mark kind={door.kind} own={door.mark} />
                        <span className='signin:min-w-0 signin:wrap-anywhere'>{words.t('door', { provider: door.label })}</span>
                    </span>
                </Button>
            ))}
            {problem && <Alert type='danger' className='signin-note'>{problem}</Alert>}
        </div>
    );
}

const Or = ({ children }: { children: ReactNode }) => (
    <p className='signin-or signin:my-4 signin:flex signin:items-center signin:gap-3 signin:text-sm signin-quiet'>
        <span className='signin:h-px signin:flex-1 signin:bg-border' />
        {children}
        <span className='signin:h-px signin:flex-1 signin:bg-border' />
    </p>
);

/** Under the button of the panel's form. */
export function ButtonsBelow() {
    const { t, ready, dir } = useWords();
    if (!ready || shown.above || !shown.providers.length || shown.providers[0]?.main) return null;

    return (
        <div dir={dir} className='signin-below'>
            <Or>{t('or')}</Or>
            <Doors doors={shown.providers} />
        </div>
    );
}

/** Before the panel's form: buttons if the owner wants them there, and everything that is told after coming back. */
export function ButtonsAbove() {
    const words = useWords();
    const checkpoint = useOpenLoginCheckpoint();
    const [state, setState] = useState<State>();
    const [waiting, setWaiting] = useState(() => cameBack() !== null);
    const [password, setPassword] = useState(false);

    useEffect(() => {
        let here = true;
        cameBack()
            ?.then((found) => {
                if (!here) return;
                setState(found);
                forgetReturn();
                if (found.checkpoint) void checkpoint(found.checkpoint);
                else setWaiting(false);
            })
            .catch(() => here && setWaiting(false));

        return () => {
            here = false;
        };
        // Once, when the page opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    if (!words.ready) return null;

    const main = shown.providers[0]?.main === true;
    const above = shown.providers.length > 0 && (main || shown.above);
    const person = state?.person;
    // "alone" folds the panel's form away. It is only out of sight, one press brings it back.
    const alone = waiting || Boolean(person) || (main && !password);
    if (!alone && !above && !state?.message) return null;

    return (
        <div dir={words.dir} className='signin-page signin:mx-auto signin:mb-4 signin:w-full signin:max-w-md signin:px-1' data-alone={alone || undefined}>
            {waiting ? (
                <Card className='signin-waiting'>
                    <Spinner centered />
                    <p role='status' className='signin:mt-3 signin:text-center signin:text-sm signin-quiet'>
                        {words.t('waiting')}
                    </p>
                </Card>
            ) : (
                <>
                    {state?.message && (
                        <Alert type={state.message.tone === 'good' ? 'success' : 'danger'} className='signin-message signin:mb-4'>
                            {sentence(words, state.message)}
                        </Alert>
                    )}
                    {person ? (
                        <NewPerson person={person} onLeave={() => setState((old) => old && { ...old, person: null })} />
                    ) : (
                        above && (
                            <Card className='signin-above'>
                                <Doors doors={shown.providers} first />
                                {main && (
                                    <Button isSecondary
                                        aria-expanded={password}
                                        className='signin-password signin:mt-3 signin:min-h-10 signin:w-full'
                                        onClick={() => setPassword(!password)}
                                    >
                                        {words.t(password ? 'password_hide' : 'password_show')}
                                    </Button>
                                )}
                            </Card>
                        )
                    )}
                </>
            )}
        </div>
    );
}
