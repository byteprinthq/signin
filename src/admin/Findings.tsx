import { sentence, type Said } from '../api';
import { useWords } from '../words';

export type Finding = Said & { tone: 'good' | 'unsure' | 'bad' };

const colours = { good: 'var(--success)', unsure: 'var(--warning)', bad: 'var(--destructive)' };

/** What the provider answered, line by line. */
export default function Findings({ lines }: { lines: Finding[] }) {
    const words = useWords();

    return (
        <ul className='signin-found signin:flex signin:flex-col signin:gap-2 signin:text-sm'>
            {lines.map((line) => (
                <li key={line.why} className='signin:flex signin:gap-2'>
                    <span className='signin-dot signin:mt-1.5 signin:size-2 signin:shrink-0 signin:rounded-full' style={{ background: colours[line.tone] }} aria-hidden />
                    <span className='signin:min-w-0 signin:wrap-anywhere'>
                        <span className='signin:sr-only'>{words.t(`look.${line.tone}` as string)} </span>
                        {sentence(words, line)}
                    </span>
                </li>
            ))}
        </ul>
    );
}
