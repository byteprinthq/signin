import { http } from '@pterodactyl/sdk';
import { open, soon } from './api';

/** Browsers offer passkeys at https addresses and at localhost only. */
export const canPasskey = () => window.isSecureContext && 'PublicKeyCredential' in window && 'credentials' in navigator;

/** The browser wants bytes, and JSON knows only text. */
const bytes = (text: string) => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/')), (sign) => sign.charCodeAt(0));

const text = (buffer: ArrayBuffer | null) =>
    btoa(Array.from(new Uint8Array(buffer ?? new ArrayBuffer(0)), (byte) => String.fromCharCode(byte)).join(''))
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');

interface Asked {
    challenge: string;
    rpId: string;
    timeout: number;
    userVerification: 'required';
}

interface AskedNew extends Omit<PublicKeyCredentialCreationOptions, 'challenge' | 'user' | 'excludeCredentials'> {
    challenge: string;
    user: { id: string; name: string; displayName: string };
    excludeCredentials: { type: 'public-key'; id: string; transports: AuthenticatorTransport[] }[];
}

/** Which word of ours fits what the browser refused, or none when it was not the browser. */
export function refusal(error: unknown): string | undefined {
    const name = error instanceof DOMException ? error.name : '';
    // Browsers do not say whether somebody pressed "cancel", took too long or has no passkey here.
    if (name === 'NotAllowedError' || name === 'AbortError') return 'passkey.nothing';
    if (name === 'InvalidStateError') return 'passkey.already';

    return name ? 'passkey.unable' : undefined;
}

/** Asks for a passkey and shows it to the panel. */
export async function signIn(redirect: string): Promise<{ complete: boolean; path: string }> {
    const { data: asked } = await http.post<Asked>(`${open}/passkey/ask`, { redirect }, soon);
    const found = (await navigator.credentials.get({ publicKey: { ...asked, challenge: bytes(asked.challenge) } })) as PublicKeyCredential | null;
    if (!found) throw new DOMException('', 'NotAllowedError');
    const said = found.response as AuthenticatorAssertionResponse;

    return (
        await http.post<{ complete: boolean; path: string }>(
            `${open}/passkey/enter`,
            { id: text(found.rawId), client: text(said.clientDataJSON), device: text(said.authenticatorData), signature: text(said.signature), person: text(said.userHandle) },
            { timeout: 20000 },
        )
    ).data;
}

/** Makes a passkey on this device and gives its public half to the panel. */
export async function add(name: string, proof: { password?: string }): Promise<void> {
    const { data: asked } = await http.post<AskedNew>(`${open}/account/passkeys/ask`, proof, soon);
    const made = (await navigator.credentials.create({
        publicKey: {
            ...asked,
            challenge: bytes(asked.challenge),
            user: { ...asked.user, id: bytes(asked.user.id) },
            excludeCredentials: asked.excludeCredentials.map((one) => ({ ...one, id: bytes(one.id) })),
        },
    })) as PublicKeyCredential | null;
    if (!made) throw new DOMException('', 'NotAllowedError');
    const said = made.response as AuthenticatorAttestationResponse;
    await http.post(`${open}/account/passkeys`, { name, client: text(said.clientDataJSON), attestation: text(said.attestationObject), transports: said.getTransports?.() ?? [] }, soon);
}

/** What a device is most likely called, as a start for the name. */
export function thisDevice(): string {
    const agent = navigator.userAgent;

    return ([['iPhone', /iPhone/], ['iPad', /iPad/], ['Android', /Android/], ['Windows', /Windows/], ['Mac', /Macintosh/], ['Linux', /Linux/]] as const).find(([, sign]) => sign.test(agent))?.[0] ?? '';
}
