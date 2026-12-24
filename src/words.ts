import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Values = Record<string, string | number>;
type Texts = { [key: string]: string | Texts };

const NAME = 'ext-signin::ui';

const load = async (language: string): Promise<Texts> => {
    const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });

    return data[language]?.[NAME] ?? {};
};

const find = (texts: Texts | undefined, key: string): string | undefined => {
    const found = key.split('.').reduce<string | Texts | undefined>((at, part) => (typeof at === 'object' ? at[part] : undefined), texts);

    return typeof found === 'string' ? found : undefined;
};

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago" in the language of the page; the panel's own fromNow() knows English only. */
function timeAgo(date: string, locale: string): string {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? (['second', 0] as const);

    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(size ? Math.trunc(seconds / size) : 0, unit);
}

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that.
 * Nothing is loaded then and people would read the names of the words. In that case they are asked for one language at a time.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('cancel') === 'cancel';
    // The panel's route knows two letters: "zh-Hans" is asked for as "zh".
    const language = locale.toLowerCase().slice(0, 2);
    const { data } = useQuery({
        queryKey: ['signin', 'words', language],
        queryFn: async () => ({ en: await load('en'), own: language === 'en' ? {} : await load(language).catch(() => ({})) }),
        // Not before the panel has tried. Until there are words nothing is said, rather than the names of the words.
        enabled: missing && ready,
        retry: true,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own = (key: string, values: Values = {}): string =>
        (find(data?.own, key) ?? find(data?.en, key) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (name in values ? String(values[name]) : all));

    const here = missing ? data !== undefined : ready;
    const say = (key: string, values?: Values): string => (!here ? '' : missing ? own(key, values) : panel(key, values));
    // The panel itself stays left to right in every language, so our own parts say which way they read.
    const dir = /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined;

    // Names and addresses keep their own direction inside an Arabic sentence.
    const apart = (values: Values = {}) => Object.fromEntries(Object.entries(values).map(([name, value]) => [name, typeof value === 'string' ? `\u2068${value}\u2069` : value]));

    return { locale, dir, ready: here, ago: (date: string) => timeAgo(date, locale), t: dir ? (key: string, values?: Values): string => say(key, apart(values)) : say };
}

export type Words = ReturnType<typeof useWords>;
