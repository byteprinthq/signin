import { KeyRound } from 'lucide-react';
import { Icon } from '@pterodactyl/sdk';
import githubBlack from './logos/github-black.svg';
import githubWhite from './logos/github-white.svg';
import google from './logos/google.svg';
import zrzur from './logos/zrzur.svg';
import type { Kind } from './shown';

/** The original logo of each provider, as NOTICE says where it is from. The second one is for light themes. */
const logos: Partial<Record<Kind, [string, string?]>> = { zrzur: [zrzur], google: [google], github: [githubWhite, githubBlack] };

/** What stands before the name of a provider: its logo, the owner's own picture, or else a plain key. The name is always beside it. */
export default function Mark({ kind, own }: { kind: Kind; own?: string | null }) {
    const [dark, light] = logos[kind] ?? (own ? [own] : []);

    return (
        <span className={`signin-mark signin-mark-${kind}`} aria-hidden>
            {!dark ? (
                <Icon icon={KeyRound} size={20} />
            ) : (
                <>
                    <img src={dark} alt='' draggable={false} className={light && 'signin-mark-dark'} />
                    {light && <img src={light} alt='' draggable={false} className='signin-mark-light' />}
                </>
            )}
        </span>
    );
}
