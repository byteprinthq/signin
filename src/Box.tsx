import type { ComponentProps, ReactNode } from 'react';
import { Alert, Dialog } from '@pterodactyl/sdk';
import { mark } from './marked';
import { useWords } from './words';

/** The panel's dialog, with classes of our own around what we put into it, so our styles never reach the dialogs of others. */
export default function Box({ title, description, children, ...rest }: ComponentProps<typeof Dialog>) {
    const { dir } = useWords();

    return (
        <Dialog
            {...rest}
            title={
                <span dir={dir} className='signin-turn signin-turn-title'>
                    {title}
                </span>
            }
            description={
                description && (
                    <span dir={dir} className='signin-turn signin-quiet'>
                        {description}
                    </span>
                )
            }
        >
            <div ref={mark} dir={dir} className='signin-box'>
                {children}
            </div>
        </Dialog>
    );
}

/** The buttons of a dialog, always in sight, and above them what was found out or went wrong. */
export function Foot({ problem, said, children }: { problem?: string; said?: ReactNode; children: ReactNode }) {
    const { dir } = useWords();

    return (
        <Dialog.Footer>
            <div dir={dir} className='signin-box signin-foot'>
                {problem && (
                    <Alert type='danger' className='signin-note signin:mb-3'>
                        {problem}
                    </Alert>
                )}
                {said}
                <div className='signin:flex signin:flex-wrap signin:justify-end signin:gap-2'>{children}</div>
            </div>
        </Dialog.Footer>
    );
}
