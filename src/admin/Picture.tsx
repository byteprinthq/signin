import { useRef, useState } from 'react';
import { Button } from '@pterodactyl/sdk';
import Field from '../Field';
import Mark from '../Mark';
import type { Kind } from '../shown';
import { useWords } from '../words';

const side = 96;

/** Draws the chosen picture once, small, and keeps only the drawing: a PNG, whatever the file was. */
async function small(file: File): Promise<string> {
    const address = URL.createObjectURL(file);
    try {
        const picture = new Image();
        picture.src = address;
        await picture.decode();
        // An SVG without a size of its own has none here.
        const [width, height] = [picture.naturalWidth || side, picture.naturalHeight || side];
        const scale = side / Math.max(width, height);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const pen = canvas.getContext('2d');
        if (!pen) throw new Error('no canvas');
        pen.imageSmoothingQuality = 'high';
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);

        return canvas.toDataURL('image/png');
    } finally {
        URL.revokeObjectURL(address);
    }
}

/** The owner's own logo for a provider we have none for. */
export default function Picture({ kind, value, problem, onChange }: { kind: Kind; value: string | null; problem?: string; onChange: (value: string | null) => void }) {
    const { t } = useWords();
    const file = useRef<HTMLInputElement>(null);
    const [unread, setUnread] = useState(false);

    return (
        <Field label={t('setup.mark')} help={t('setup.mark_text')} problem={problem ?? (unread ? t('wrong.mark') : undefined)}>
            {(wiring) => (
                <div className='signin-picture signin:flex signin:flex-wrap signin:items-center signin:gap-3'>
                    <Mark kind={kind} own={value} />
                    <input
                        ref={file}
                        type='file'
                        accept='image/png,image/jpeg,image/webp,image/svg+xml'
                        className='signin:sr-only'
                        tabIndex={-1}
                        aria-hidden
                        onChange={(event) => {
                            const chosen = event.target.files?.[0];
                            event.target.value = '';
                            if (!chosen) return;
                            setUnread(false);
                            small(chosen).then(onChange, () => setUnread(true));
                        }}
                    />
                    <Button {...wiring} isSecondary className='signin:min-h-10' onClick={() => file.current?.click()}>
                        {t('setup.mark_pick')}
                    </Button>
                    {value && (
                        <Button isSecondary className='signin:min-h-10' onClick={() => onChange(null)}>
                            {t('setup.mark_drop')}
                        </Button>
                    )}
                </div>
            )}
        </Field>
    );
}
