<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Managed sign-ups through OAuth: when one of the application's own OAuth
 * clients pushes a sign-in with prompt=create, it gets a single-use invite,
 * which PrefillSignupInvite fills into the PDS's sign-up form.
 *
 * Only the application can push a request as its own client, since the
 * push is signed with the client's key, so the invite still only reaches
 * people who started at the application. Sign-ups started by any other
 * client get no code, and the PDS refuses them.
 */
class OAuthSignUpInvites extends Hook
{
    public const CACHE_PREFIX = 'atp-appview:hosting:oauth-invite:';

    public function __construct(
        private readonly HostManager $host,
        private readonly Cache $cache,
    ) {
    }

    public function methods(): array
    {
        return $this->host->signUpMode() === SignUpMode::Managed ? ['oauth/par'] : [];
    }

    public function after(Request $request, Response $response): Response
    {
        $clients = (array) config('atp-appview.hosting.sign_up.oauth_clients', []);

        if (! $response->isSuccessful()
            || $request->input('prompt') !== 'create'
            || ! in_array($request->input('client_id'), $clients, true)) {
            return $response;
        }

        $requestUri = json_decode((string) $response->getContent(), true)['request_uri'] ?? null;

        if (! is_string($requestUri) || $requestUri === '') {
            return $response;
        }

        $invite = $this->host->signUp()->invite();
        $this->cache->put(self::CACHE_PREFIX.hash('sha256', $requestUri), $invite->code, $invite->expires_at);

        return $response;
    }

    /**
     * The invite issued for a pushed sign-in, if there is one.
     */
    public static function codeFor(Cache $cache, string $requestUri): ?string
    {
        $code = $cache->get(self::CACHE_PREFIX.hash('sha256', $requestUri));

        return is_string($code) ? $code : null;
    }
}
