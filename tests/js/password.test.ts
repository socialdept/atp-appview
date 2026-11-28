import { beforeEach, describe, expect, it, vi } from 'vitest';

const vouch = vi.fn(async (..._args: unknown[]) => undefined);
const lookups: Array<() => Response> = [];
const pds: Array<(url: string, init: RequestInit) => Response> = [];
const sent: Array<{ url: string; init: RequestInit }> = [];

vi.mock('../../resources/js/dpop-keys', () => ({
    getDpopKeyHandle: async () => null,
    deleteKeyPair: async () => undefined,
}));

vi.mock('../../resources/js/http', async () => {
    class AssertionRefusedError extends Error {}

    return {
        AssertionRefusedError,
        clientAssertion: vi.fn(),
        errorMessage: async (_response: Response, fallback: string) => fallback,
        appFetch: vi.fn(async () => lookups.shift()!()),
    };
});

vi.mock('../../resources/js/server-session', () => ({
    vouchFor: (...args: unknown[]) => vouch(...args),
}));

const { configureAtproto } = await import('../../resources/js/config');
const session = await import('../../resources/js/session');
const { passwordAccount, signInWithPassword, PasswordSignInError } =
    await import('../../resources/js/password');

const route = (path: string) => ({ url: () => path });

configureAtproto({
    routes: {
        prepare: route('/oauth/prepare'),
        clientAssertion: route('/oauth/client-assertion'),
        flow: route('/oauth/flow'),
        account: route('/oauth/account'),
        startSession: route('/session'),
        endSession: route('/session'),
        passwordAccount: route('/password/account'),
    },
    sessionMethod: 'com.example.createSession',
    audience: 'did:web:app.example',
});

const DID = 'did:plc:alice';
const PDS = 'https://pds.example';

const json = (status: number, body: unknown) =>
    new Response(JSON.stringify(body), { status });

const jwt = (expiresIn: number) =>
    `x.${btoa(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + expiresIn }))}.y`;

const found = () =>
    json(200, {
        password: true,
        account: {
            did: DID,
            handle: 'alice.example.social',
            pds: PDS,
            entryway: 'https://entryway.example',
        },
    });

const created = (access = jwt(7200), refresh = 'refresh-1') =>
    json(200, {
        did: DID,
        handle: 'alice.example.social',
        accessJwt: access,
        refreshJwt: refresh,
    });

beforeEach(() => {
    const data = new Map<string, string>();
    vi.stubGlobal('localStorage', {
        getItem: (k: string) => data.get(k) ?? null,
        setItem: (k: string, v: string) => void data.set(k, String(v)),
        removeItem: (k: string) => void data.delete(k),
    });
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit = {}) => {
            sent.push({ url, init });

            return pds.shift()!(url, init);
        }),
    );
    lookups.length = 0;
    pds.length = 0;
    sent.length = 0;
    vouch.mockClear();
});

const header = (init: RequestInit, name: string) =>
    new Headers(init.headers).get(name);

describe('looking up an account', () => {
    it('returns the account when it signs in with a password', async () => {
        lookups.push(found);

        expect(await passwordAccount('alice.example.social')).toEqual({
            did: DID,
            handle: 'alice.example.social',
            pds: PDS,
            entryway: 'https://entryway.example',
        });
    });

    it('returns null for an account that signs in with OAuth', async () => {
        lookups.push(() => json(200, { password: false }));

        expect(await passwordAccount('bob.bsky.social')).toBeNull();
    });
});

describe('signing in', () => {
    it('signs in at the PDS, keeps the session and starts the server session', async () => {
        lookups.push(found);
        pds.push(() => created());

        const signedIn = await signInWithPassword({
            identifier: DID,
            password: 'secret',
        });

        expect(sent[0].url).toBe(`${PDS}/xrpc/com.atproto.server.createSession`);
        expect(JSON.parse(String(sent[0].init.body))).toEqual({
            identifier: 'alice.example.social',
            password: 'secret',
        });
        expect(signedIn.authType).toBe('legacy');
        expect(signedIn.issuer).toBe('https://entryway.example');
        expect(session.currentSession()?.tokens.refreshToken).toBe('refresh-1');
        expect(
            new Date(signedIn.tokens.expiresAt).getTime() - Date.now(),
        ).toBeGreaterThan(7000 * 1000);
        expect(vouch).toHaveBeenCalledWith(
            { did: DID, pds: PDS, accessToken: signedIn.tokens.accessToken },
            null,
        );
    });

    it('sends the emailed code', async () => {
        lookups.push(found);
        pds.push(() => created());

        await signInWithPassword({
            identifier: 'alice.example.social',
            password: 'secret',
            authFactorToken: ' ABCDE-12345 ',
        });

        expect(JSON.parse(String(sent[0].init.body)).authFactorToken).toBe(
            'ABCDE-12345',
        );
    });

    it.each([
        [401, 'AuthFactorTokenRequired', 'AuthFactorTokenRequired'],
        [401, 'AuthenticationRequired', 'InvalidCredentials'],
        [401, 'AccountTakedown', 'AccountTakedown'],
        [429, 'RateLimitExceeded', 'RateLimited'],
        [500, 'InternalServerError', 'Failed'],
    ])('names a %i %s refusal', async (status, error, reason) => {
        lookups.push(found);
        pds.push(() => json(status, { error, message: 'from the PDS' }));

        const failure = await signInWithPassword({
            identifier: 'alice.example.social',
            password: 'wrong',
        }).catch((e) => e);

        expect(failure).toBeInstanceOf(PasswordSignInError);
        expect(failure.reason).toBe(reason);
        expect(session.currentSession()).toBeNull();
    });

    it('refuses an account that signs in with OAuth before sending the password', async () => {
        lookups.push(() => json(200, { password: false }));

        const failure = await signInWithPassword({
            identifier: 'bob.bsky.social',
            password: 'secret',
        }).catch((e) => e);

        expect(failure.reason).toBe('NotAllowed');
        expect(sent).toHaveLength(0);
    });

    it('refuses an answer for another account', async () => {
        lookups.push(found);
        pds.push(() =>
            json(200, {
                did: 'did:plc:mallory',
                accessJwt: jwt(7200),
                refreshJwt: 'r',
            }),
        );

        const failure = await signInWithPassword({
            identifier: 'alice.example.social',
            password: 'secret',
        }).catch((e) => e);

        expect(failure.reason).toBe('Failed');
        expect(session.currentSession()).toBeNull();
    });
});

describe('a password session', () => {
    async function signedIn(access = jwt(7200)) {
        lookups.push(found);
        pds.push(() => created(access));
        await signInWithPassword({
            identifier: 'alice.example.social',
            password: 'secret',
        });
        sent.length = 0;
    }

    // Signed in a while ago: the access token is about to expire.
    async function aboutToExpire() {
        await signedIn();
        const current = session.currentSession()!;
        session.saveSession({
            ...current,
            tokens: {
                ...current.tokens,
                expiresAt: new Date(Date.now() + 30_000).toISOString(),
            },
        });
    }

    it('calls the PDS with a bearer token', async () => {
        await signedIn('access-a');
        pds.push(() => json(200, { ok: true }));

        const response = await session.pdsFetch(
            DID,
            '/xrpc/com.atproto.repo.createRecord',
            { method: 'POST', body: '{}' },
        );

        expect(response.ok).toBe(true);
        expect(sent[0].url).toBe(`${PDS}/xrpc/com.atproto.repo.createRecord`);
        expect(header(sent[0].init, 'Authorization')).toBe('Bearer access-a');
    });

    it('refreshes an expired token at the PDS and sends the request again', async () => {
        await signedIn();
        const fresh = jwt(7200);
        pds.push(() => json(400, { error: 'ExpiredToken' }));
        pds.push(() => created(fresh, 'refresh-2'));
        pds.push(() => json(200, { ok: true }));

        const response = await session.pdsFetch(DID, '/xrpc/com.example.thing');

        expect(response.ok).toBe(true);
        expect(sent[1].url).toBe(`${PDS}/xrpc/com.atproto.server.refreshSession`);
        expect(header(sent[1].init, 'Authorization')).toBe('Bearer refresh-1');
        expect(header(sent[2].init, 'Authorization')).toBe(`Bearer ${fresh}`);
        expect(session.currentSession()?.tokens.refreshToken).toBe('refresh-2');
    });

    it('refreshes ahead of expiry', async () => {
        await aboutToExpire();
        pds.push(() => created(jwt(7200), 'refresh-2'));

        const fresh = await session.freshSession(DID);

        expect(sent[0].url).toBe(`${PDS}/xrpc/com.atproto.server.refreshSession`);
        expect(fresh.tokens.refreshToken).toBe('refresh-2');
    });

    it('expires when the PDS refuses the refresh token', async () => {
        await aboutToExpire();
        pds.push(() => json(400, { error: 'ExpiredToken' }));

        await expect(session.freshSession(DID)).rejects.toBeInstanceOf(
            session.SessionExpiredError,
        );
        expect(session.account(DID)?.tokens).toBeNull();
        expect(session.account(DID)?.authType).toBe('legacy');
    });

    it('survives a refresh the PDS could not answer', async () => {
        await aboutToExpire();
        pds.push(() => json(502, {}));

        await expect(session.freshSession(DID)).rejects.toBeInstanceOf(
            session.TransientSessionError,
        );
        expect(session.account(DID)?.tokens?.refreshToken).toBe('refresh-1');
    });

    it('ends at the PDS on sign-out', async () => {
        await signedIn();
        pds.push(() => new Response(null, { status: 200 }));

        await session.revokeSession(session.currentSession()!);

        expect(sent[0].url).toBe(`${PDS}/xrpc/com.atproto.server.deleteSession`);
        expect(header(sent[0].init, 'Authorization')).toBe('Bearer refresh-1');
    });

    it('vouches for the server session with a bearer token', async () => {
        await signedIn('access-a');
        vouch.mockClear();

        await session.startServerSession(DID);

        expect(vouch).toHaveBeenCalledWith(
            { did: DID, pds: PDS, accessToken: 'access-a' },
            null,
        );
    });
});
