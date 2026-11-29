<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses handles under the handle domain whose name is on the
 * application's reserved list, at sign-up and on a handle change. The
 * reference PDS reserves about a thousand common names itself, so the list
 * holds the application's own, such as its name. The refusal matches the
 * PDS's own.
 */
class ReservedHandles extends Hook
{
    public function __construct(
        private readonly Repository $config,
    ) {
    }

    public function methods(): array
    {
        return ['com.atproto.server.createAccount', 'com.atproto.identity.updateHandle', self::SIGN_UP_API, self::HANDLE_CHECK_API];
    }

    public function before(Request $request): ?Response
    {
        $handle = strtolower(trim((string) ($this->body($request)['handle'] ?? '')));
        $domain = '.'.strtolower(ltrim((string) $this->config->get('atp-appview.hosting.handle_domain'), '.'));

        if ($handle === '' || ! str_ends_with($handle, $domain)) {
            return null;
        }

        $name = substr($handle, 0, -strlen($domain));
        $reserved = array_map('strtolower', (array) $this->config->get('atp-appview.hosting.proxy.reserved_handles', []));

        if (in_array($name, $reserved, true)) {
            return $this->refuse($request, 'HandleNotAvailable', ['error' => 'handle_unavailable', 'reason' => 'taken'], 'Reserved handle');
        }

        return null;
    }
}
