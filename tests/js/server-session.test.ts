import { describe, expect, it, vi } from 'vitest';

const pdsUrls: string[] = [];

vi.mock('../../resources/js/dpop', () => ({
    dpopFetch: vi.fn(async (url: string) => {
        pdsUrls.push(url);

        return new Response(JSON.stringify({ token: 'service-token' }));
    }),
}));

const appCalls: { body: unknown; headers: Record<string, string> }[] = [];
let appAnswer = () => new Response('{}');

vi.mock('../../resources/js/http', () => ({
    appFetch: vi.fn(async (_url: string, init: RequestInit) => {
        appCalls.push({
            body: init.body ? JSON.parse(String(init.body)) : null,
            headers: init.headers as Record<string, string>,
        });

        return appAnswer();
    }),
    errorMessage: async (_response: Response, fallback: string) => fallback,
}));

const { configureAtproto } = await import('../../resources/js/config');
const { InviteRefusedError, InviteRequiredError, vouchFor } = await import(
    '../../resources/js/server-session'
);

const route = (path: string) => ({ url: () => path });

describe('vouchFor', () => {
    it('asks the PDS for a token addressed to the full service reference', async () => {
        configureAtproto({
            routes: {
                prepare: route('/oauth/prepare'),
                clientAssertion: route('/oauth/client-assertion'),
                flow: route('/oauth/flow'),
                account: route('/oauth/account'),
                startSession: route('/session'),
                endSession: route('/session'),
            },
            sessionMethod: 'com.example.createSession',
            audience: 'did:web:app.example#atproto_appview',
            signOut: null,
        });

        await vouchFor(
            { did: 'did:plc:alice', pds: 'https://pds.example', accessToken: 'access' },
            { privateKey: 'k', publicJwk: {} } as never,
        );

        const query = new URL(pdsUrls[0]).searchParams;

        expect(query.get('aud')).toBe('did:web:app.example#atproto_appview');
        expect(query.get('lxm')).toBe('com.example.createSession');
    });

    const alice = { did: 'did:plc:alice', pds: 'https://pds.example', accessToken: 'access' };
    const key = { privateKey: 'k', publicJwk: {} } as never;

    it('sends an invite code with the session start when given one', async () => {
        appCalls.length = 0;
        appAnswer = () => new Response('{}');

        await vouchFor(alice, key, { invite: 'example-abcde-12345' });

        expect(appCalls[0].body).toEqual({ invite: 'example-abcde-12345' });
        expect(appCalls[0].headers['Content-Type']).toBe('application/json');
    });

    it('turns the invite gate into InviteRequiredError', async () => {
        appAnswer = () =>
            new Response(JSON.stringify({ error: 'InviteRequired', message: 'An invite is needed to sign in here.' }), { status: 403 });

        const error = await vouchFor(alice, key).catch((e) => e);

        expect(error).toBeInstanceOf(InviteRequiredError);
        expect(error).not.toBeInstanceOf(InviteRefusedError);
        expect(error.did).toBe('did:plc:alice');
        expect(error.message).toBe('An invite is needed to sign in here.');
    });

    it('turns a code that cannot be used into InviteRefusedError, with its reason', async () => {
        appAnswer = () =>
            new Response(JSON.stringify({ error: 'InvalidInviteCode', message: 'The invite code has expired.' }), { status: 403 });

        const error = await vouchFor(alice, key, { invite: 'old' }).catch((e) => e);

        expect(error).toBeInstanceOf(InviteRefusedError);
        expect(error).toBeInstanceOf(InviteRequiredError);
        expect(error.message).toBe('The invite code has expired.');
    });
});
