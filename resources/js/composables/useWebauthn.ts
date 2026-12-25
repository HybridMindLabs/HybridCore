/**
 * Bridges the browser's WebAuthn API (which speaks ArrayBuffer) and the
 * server (which speaks base64url JSON, per lbuchs/webauthn's encoding mode)
 * for both ceremonies: registering a new passkey and verifying one at login.
 */

function base64urlToBuffer(value: string): ArrayBuffer {
    const padded = value.replace(/-/g, '+').replace(/_/g, '/').padEnd(value.length + ((4 - (value.length % 4)) % 4), '=');
    const binary = atob(padded);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return bytes.buffer;
}

function bufferToBase64url(buffer: ArrayBuffer): string {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.byteLength; i++) binary += String.fromCharCode(bytes[i]);
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

export function webauthnSupported(): boolean {
    return typeof window !== 'undefined' && !!window.PublicKeyCredential;
}

interface EncodedCredentialDescriptor {
    id: string;
    type: PublicKeyCredentialType;
    transports?: AuthenticatorTransport[];
}

export interface WebAuthnCreateOptions {
    publicKey: Omit<PublicKeyCredentialCreationOptions, 'challenge' | 'user' | 'excludeCredentials'> & {
        challenge: string;
        user: Omit<PublicKeyCredentialUserEntity, 'id'> & { id: string };
        excludeCredentials?: EncodedCredentialDescriptor[];
    };
}

export interface WebAuthnGetOptions {
    publicKey: Omit<PublicKeyCredentialRequestOptions, 'challenge' | 'allowCredentials'> & {
        challenge: string;
        allowCredentials?: EncodedCredentialDescriptor[];
    };
}

/** Walks the server's getCreateArgs() JSON back into real ArrayBuffers, calls navigator.credentials.create(), and returns the base64url pieces the server needs back. */
export async function createPasskey(options: WebAuthnCreateOptions): Promise<{ clientDataJSON: string; attestationObject: string }> {
    const raw = options.publicKey;
    const publicKey: PublicKeyCredentialCreationOptions = {
        ...raw,
        challenge: base64urlToBuffer(raw.challenge),
        user: { ...raw.user, id: base64urlToBuffer(raw.user.id) },
        excludeCredentials: Array.isArray(raw.excludeCredentials)
            ? raw.excludeCredentials.map((c) => ({ ...c, id: base64urlToBuffer(c.id) }))
            : undefined,
    };

    const credential = (await navigator.credentials.create({ publicKey })) as PublicKeyCredential | null;
    if (!credential) throw new Error('No credential returned');

    const response = credential.response as AuthenticatorAttestationResponse;

    return {
        clientDataJSON: bufferToBase64url(response.clientDataJSON),
        attestationObject: bufferToBase64url(response.attestationObject),
    };
}

/** Same idea for the login ceremony: navigator.credentials.get() against the server's getGetArgs() challenge. */
export async function getPasskeyAssertion(
    options: WebAuthnGetOptions,
): Promise<{ id: string; clientDataJSON: string; authenticatorData: string; signature: string }> {
    const raw = options.publicKey;
    const publicKey: PublicKeyCredentialRequestOptions = {
        ...raw,
        challenge: base64urlToBuffer(raw.challenge),
        allowCredentials: Array.isArray(raw.allowCredentials)
            ? raw.allowCredentials.map((c) => ({ ...c, id: base64urlToBuffer(c.id) }))
            : undefined,
    };

    const credential = (await navigator.credentials.get({ publicKey })) as PublicKeyCredential | null;
    if (!credential) throw new Error('No credential returned');

    const response = credential.response as AuthenticatorAssertionResponse;

    return {
        id: bufferToBase64url(credential.rawId),
        clientDataJSON: bufferToBase64url(response.clientDataJSON),
        authenticatorData: bufferToBase64url(response.authenticatorData),
        signature: bufferToBase64url(response.signature),
    };
}
