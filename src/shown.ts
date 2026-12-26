export type Kind = 'zrzur' | 'google' | 'microsoft' | 'github' | 'gitlab' | 'twitch' | 'steam' | 'oidc' | 'oauth';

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
    passkeys: boolean;
    providers: Door[];
}

export let shown: Shown = { above: false, passkeys: false, providers: [] };

export const tell = (config: Partial<Shown>) => {
    shown = { above: config.above === true, passkeys: config.passkeys === true, providers: Array.isArray(config.providers) ? config.providers : [] };
};
