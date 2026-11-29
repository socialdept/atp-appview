import { dpopFetch } from './dpop';
import type { DPoPKeyHandle } from './dpop-keys';
import { appFetch, errorMessage } from './http';
import { config } from './config';

/**
 * How the browser proves to this app who is signed in, so the server can
 * keep an ordinary Laravel session without holding a token: a service auth
 * token from the account's own PDS, signed with its repo key, addressed to
 * this app and bound to one method.
 */
/**
 * Start a server session for an account whose access token is valid now.
 * Takes the token and key directly, because it also runs in the middle of a
 * refresh, under the lock a fresh-session lookup would wait on.
 */
export async function vouchFor(
    session: { did: string; pds: string; accessToken: string },
    // Null for a legacy session, whose token is a plain bearer token.
    key: DPoPKeyHandle | null,
    // An invite code to redeem first, behind the app's invite gate.
    options: { invite?: string } = {},
): Promise<void> {
    const { sessionMethod, audience, routes } = config();

    if (!sessionMethod || !audience) {
        throw new Error(
            'Set atp-appview.auth.frontend.session_method and the service auth audience.',
        );
    }

    // The full service reference, fragment included. A PDS checks a granular
    // rpc scope's audience against this exactly, and those always name the
    // service (did:web:example.com#atproto_appview), never the bare DID.
    const query = new URLSearchParams({
        aud: audience,
        lxm: sessionMethod,
        exp: String(Math.floor(Date.now() / 1000) + 60),
    });

    const url = `${session.pds}/xrpc/com.atproto.server.getServiceAuth?${query}`;
    const minted = key
        ? await dpopFetch(url, {}, key, session.accessToken)
        : await fetch(url, {
              headers: { Authorization: `Bearer ${session.accessToken}` },
          });

    if (!minted.ok) {
        throw new Error('Your PDS would not vouch for you.');
    }

    const { token } = await minted.json();

    const started = await appFetch(routes.startSession.url(), {
        method: 'POST',
        headers: {
            Authorization: `Bearer ${token}`,
            ...(options.invite ? { 'Content-Type': 'application/json' } : {}),
        },
        ...(options.invite
            ? { body: JSON.stringify({ invite: options.invite }) }
            : {}),
    });

    if (!started.ok) {
        const refusal = await started
            .clone()
            .json()
            .catch(() => null);

        if (refusal?.error === 'InviteRequired') {
            throw new InviteRequiredError(session.did, refusal.message);
        }

        if (refusal?.error === 'InvalidInviteCode') {
            throw new InviteRefusedError(session.did, refusal.message);
        }

        throw new Error(
            await errorMessage(started, 'Could not start your session.'),
        );
    }
}

/**
 * The app's invite gate turned the account away: it needs an invite code to
 * sign in here. The account is still signed in at its own PDS. `redeem()`
 * starts the session again with a code, and throws InviteRefusedError when
 * the code cannot be used.
 */
export class InviteRequiredError extends Error {
    redeem: (code: string) => Promise<void> = () =>
        Promise.reject(new Error('Start the session again with the code.'));

    constructor(
        readonly did: string,
        message = 'An invite is needed to sign in here.',
    ) {
        super(message);
        this.name = 'InviteRequiredError';
    }
}

/**
 * An invite code that cannot be used, with the reason as its message.
 */
export class InviteRefusedError extends InviteRequiredError {
    constructor(did: string, message = 'The invite code cannot be used.') {
        super(did, message);
        this.name = 'InviteRefusedError';
    }
}
