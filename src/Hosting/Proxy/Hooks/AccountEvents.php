<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Changes;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use SocialDept\AtpAppview\Hosting\Support\AccessToken;
use SocialDept\AtpAppview\Hosting\Support\EventSource;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account changes people make themselves, seen on their way to the PDS:
 * activating, deactivating and deleting their account, and changing their
 * handle. Fires AccountActivated, AccountDeactivated and HandleChanged once
 * the PDS has made the change. Only when events come from the proxy.
 */
class AccountEvents extends Hook
{
    private const METHODS = [
        'com.atproto.server.activateAccount',
        'com.atproto.server.deactivateAccount',
        'com.atproto.server.deleteAccount',
        'com.atproto.identity.updateHandle',
    ];

    public function __construct(
        private readonly Changes $changes,
    ) {
    }

    public function methods(): array
    {
        return EventSource::proxy() ? self::METHODS : [];
    }

    public function after(Request $request, Response $response): Response
    {
        if (! $response->isSuccessful()) {
            return $response;
        }

        $path = $request->path();
        $method = substr($path, strrpos($path, '/') + 1);
        $body = $this->body($request);

        // deleteAccount is signed with the password and an emailed code, so the body names the account.
        $did = $method === 'com.atproto.server.deleteAccount' ? ($body['did'] ?? null) : AccessToken::subject($request);

        if (! is_string($did) || ! str_starts_with($did, 'did:')) {
            return $response;
        }

        $change = match ($method) {
            'com.atproto.server.activateAccount' => ['type' => 'account', 'did' => $did, 'active' => true, 'status' => null],
            'com.atproto.server.deactivateAccount' => ['type' => 'account', 'did' => $did, 'active' => false, 'status' => 'deactivated'],
            'com.atproto.server.deleteAccount' => ['type' => 'account', 'did' => $did, 'active' => false, 'status' => 'deleted'],
            'com.atproto.identity.updateHandle' => ['type' => 'identity', 'did' => $did, 'handle' => strtolower((string) ($body['handle'] ?? ''))],
            default => null,
        };

        if ($change !== null) {
            $this->changes->handle([$change + ['seq' => null]]);
        }

        return $response;
    }
}
