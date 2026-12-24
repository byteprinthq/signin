import { useEffect, useId, useRef, type ReactNode } from 'react';
import { Label } from '@pterodactyl/sdk';

interface Wiring {
    id: string;
    'aria-invalid'?: true;
    'aria-describedby'?: string;
}

/** A label, what it belongs to, and one line below: what is wrong with it, or else what helps. */
export default function Field({ label, help, problem, children }: { label: string; help?: ReactNode; problem?: string; children: (wiring: Wiring) => ReactNode }) {
    const id = useId();
    const below = `${id}-below`;

    return (
        <div className='signin-field'>
            <Label htmlFor={id}>{label}</Label>
            {children({ id, 'aria-invalid': problem ? true : undefined, 'aria-describedby': problem || help ? below : undefined })}
            {problem ? (
                <p id={below} role='alert' className='signin-wrong signin:mt-1 signin:text-sm'>
                    {problem}
                </p>
            ) : (
                help && (
                    <p id={below} className='signin:mt-1 signin:text-sm signin-quiet'>
                        {help}
                    </p>
                )
            )}
        </div>
    );
}

/** For a form: goes to the first field with something wrong in it. */
export function useFirstWrong(wrong: unknown) {
    const form = useRef<HTMLFormElement>(null);
    useEffect(() => form.current?.querySelector<HTMLElement>('[aria-invalid=true]')?.focus(), [wrong]);

    return form;
}
