export type Kind = 'zrzur' | 'google' | 'github' | 'oidc' | 'oauth';

export interface Door {
    slug: string;
    label: string;
    kind: Kind;
    /** Where the owner's own picture is, if there is one. */
    mark?: string | null;
    main?: boolean;
}

/** What the page itself was told: the ways in, main one first. */
export interface Shown {
    above: boolean;
    providers: Door[];
}

export let shown: Shown = { above: false, providers: [] };

export const tell = (config: Partial<Shown>) => {
    shown = { above: config.above === true, providers: Array.isArray(config.providers) ? config.providers : [] };
};
