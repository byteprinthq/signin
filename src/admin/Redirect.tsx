import { Alert, Button, CopyOnClick, Spinner } from '@pterodactyl/sdk';
import Field from '../Field';
import { explain } from '../api';
import type { Kind } from '../shown';
import { useWords } from '../words';

/** An address Google does not take: a number, a name without a dot, or an ending nobody can own. Only "localhost" is let through. */
const homemade = (host: string) => host !== 'localhost' && (/^[\d.]+$|^\[/.test(host) || !host.includes('.') || /\.(localhost|local|internal|lan|test|home\.arpa)$/.test(host));

/**
 * The address people are sent back to. PHP makes it from APP_URL and sends the same one to the provider. The panel answers at the
 * top of its address only, so it is right exactly when APP_URL is what this browser has open. If not, that is said instead.
 */
export default function Redirect({ kind, address, problem, onAgain }: { kind: Kind; address?: string; problem?: unknown; onAgain: () => void }) {
    const words = useWords();
    const { t } = words;
    const label = t('setup.redirect');
    if (!address) {
        return (
            <Field label={label}>
                {() =>
                    problem ? (
                        <div className='signin:flex signin:flex-wrap signin:items-center signin:gap-3'>
                            <p className='signin:text-sm'>{explain(words, problem)}</p>
                            <Button isSecondary className='signin:min-h-10' onClick={onAgain}>
                                {t('again')}
                            </Button>
                        </div>
                    ) : (
                        <Spinner size='small' />
                    )
                }
            </Field>
        );
    }

    const here = window.location.origin;
    const home = address.slice(0, address.lastIndexOf('/extensions/signin/back/'));
    if (home !== here) {
        const same = URL.canParse(home) && new URL(home).origin === here;

        return (
            <Alert type='danger' className='signin-note signin-calm signin-elsewhere'>
                {t(same ? 'setup.spelled' : 'setup.elsewhere', { home, here })}
            </Alert>
        );
    }

    const { protocol, hostname } = window.location;
    const plain = protocol === 'http:' && !['localhost', '127.0.0.1'].includes(hostname);

    return (
        <>
            {/* Steam is told the address at every sign-in, so there is nothing to enter anywhere. */}
            {kind !== 'steam' && (
                <Field label={label} help={t('setup.redirect_text')}>
                    {(wiring) => (
                        <div className='signin:flex signin:items-center signin:gap-2'>
                            {/* In full, however long: nobody can compare an address whose end is out of sight. */}
                            <output {...wiring} dir='ltr' className='signin-redirect signin:min-w-0 signin:flex-1 signin:rounded signin:border signin:border-border signin:px-3 signin:py-2 signin:text-sm signin:wrap-anywhere signin:select-all'>
                                {address}
                            </output>
                            <CopyOnClick text={address}>
                                <Button isSecondary className='signin:min-h-10'>
                                    {t('setup.copy')}
                                </Button>
                            </CopyOnClick>
                        </div>
                    )}
                </Field>
            )}
            {kind === 'google' && (plain || homemade(hostname)) ? (
                <Alert type='warning' className='signin-note signin-calm'>{t('setup.google_name')}</Alert>
            ) : (
                plain && <Alert type='warning' className='signin-note signin-calm'>{t('setup.no_https')}</Alert>
            )}
        </>
    );
}
