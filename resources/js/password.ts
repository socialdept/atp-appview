import { appFetch, errorMessage } from './http';
import { config } from './config';
import {
    legacyTokens,
    saveSession,
    startServerSession,
} from './session';
import type { AtpSession } from './session';

/**
 * Signing in with a password, for accounts on a PDS or behind an entryway
 * the app lets do so. The browser signs in at the account's PDS and holds
 * the session like any other. A PDS behind an entryway forwards the
 * sign-in, refresh and sign-out there itself, and accepts the tokens the
 * entryway issues. The server only says whether an account may, and starts
 * its own session from a service auth token as usual.
 */
export interface PasswordAccount {
    did: string;
    handle: string | null;
    // Where the account's repo lives, from its DID document.
    pds: string;
    // Where that PDS signs its accounts in: the PDS itself, or the entryway
    // it sits behind, such as https://bsky.social.
    entryway: string;
}

export type PasswordSignInFailure =
    // The account has an email second factor. Ask for the emailed code and
    // sign in again with it.
    | 'AuthFactorTokenRequired'
    // The handle or the password is wrong. The PDS does not say which.
    | 'InvalidCredentials'
    | 'AccountTakedown'
    | 'RateLimited'
    // The account does not sign in with a password here. Use signIn().
    | 'NotAllowed'
    | 'Failed';

export class PasswordSignInError extends Error {
    constructor(
        public readonly reason: PasswordSignInFailure,
        message: string,
    ) {
        super(message);
        this.name = 'PasswordSignInError';
    }
}

/**
 * The account behind a handle or DID, when it signs in here with a password,
 * or null when it signs in with OAuth. Lets a sign-in form ask for the
 * password only once the handle turns out to be on such a PDS.
 */
export async function passwordAccount(
    identifier: string,
): Promise<PasswordAccount | null> {
    const route = config().routes.passwordAccount;

    if (!route) {
        throw new Error('Pass routes.passwordAccount to configureAtproto().');
    }

    const response = await appFetch(route.url(), {
        method: 'POST',
        body: JSON.stringify({ identifier: identifier.trim() }),
    });

    if (!response.ok) {
        throw new PasswordSignInError(
            'Failed',
            await errorMessage(response, 'Could not look up that account.'),
        );
    }

    const body = await response.json();

    return body.password ? (body.account as PasswordAccount) : null;
}

/**
 * Sign in with a handle or DID and the account's password, then start the
 * server session. Pass the code the PDS emailed when the first attempt
 * failed with AuthFactorTokenRequired.
 */
export async function signInWithPassword(options: {
    identifier: string;
    password: string;
    authFactorToken?: string;
}): Promise<AtpSession> {
    const found = await passwordAccount(options.identifier);

    if (!found) {
        throw new PasswordSignInError(
            'NotAllowed',
            'This account signs in through its own server.',
        );
    }

    let response: Response;

    try {
        response = await fetch(
            `${found.pds}/xrpc/com.atproto.server.createSession`,
            {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    // The PDS signs in by handle or email, not by DID.
                    identifier: found.handle ?? options.identifier.trim(),
                    password: options.password,
                    ...(options.authFactorToken
                        ? { authFactorToken: options.authFactorToken.trim() }
                        : {}),
                }),
            },
        );
    } catch {
        throw new PasswordSignInError(
            'Failed',
            'Could not reach your server. Try again.',
        );
    }

    const body = await response.json().catch(() => null);

    if (!response.ok) {
        throw refusal(response.status, body);
    }

    // The PDS answered for someone else: never sign in as an account the
    // server did not look up.
    if (body?.did !== found.did) {
        throw new PasswordSignInError(
            'Failed',
            'Your server answered for another account.',
        );
    }

    const session: AtpSession = {
        did: found.did,
        handle: body.handle ?? found.handle,
        pds: found.pds,
        issuer: found.entryway ?? found.pds,
        tokenEndpoint: '',
        revocationEndpoint: null,
        authType: 'legacy',
        tokens: legacyTokens(body),
    };

    saveSession(session);
    await startServerSession(session.did);

    return session;
}

function refusal(
    status: number,
    body: { error?: unknown; message?: unknown } | null,
): PasswordSignInError {
    const message = typeof body?.message === 'string' ? body.message : null;

    switch (body?.error) {
        case 'AuthFactorTokenRequired':
            return new PasswordSignInError(
                'AuthFactorTokenRequired',
                'Enter the code sent to your email.',
            );
        case 'AuthenticationRequired':
            return new PasswordSignInError(
                'InvalidCredentials',
                'The handle or password is incorrect.',
            );
        case 'AccountTakedown':
            return new PasswordSignInError(
                'AccountTakedown',
                'This account has been taken down.',
            );
    }

    if (status === 429 || body?.error === 'RateLimitExceeded') {
        return new PasswordSignInError(
            'RateLimited',
            'Too many attempts. Try again later.',
        );
    }

    return new PasswordSignInError(
        'Failed',
        status >= 500 || !message ? 'Could not sign in. Try again.' : message,
    );
}
