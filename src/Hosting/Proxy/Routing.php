<?php

namespace SocialDept\AtpAppview\Hosting\Proxy;

use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Proxy\Hooks\PrefillSignupInvite;

/**
 * What the web server in front of the PDS needs to know: its names, where
 * the application and the PDS listen, and which paths go through the
 * application because a hook runs on them. appview:host:caddy and appview:host:nginx print
 * the same routing for each server.
 */
final class Routing
{
    /**
     * @param  list<string>  $paths
     */
    private function __construct(
        public readonly string $hostname,
        public readonly string $handleDomain,
        public readonly string $app,
        public readonly string $appHost,
        public readonly string $pds,
        public readonly string $prefix,
        public readonly array $paths,
    ) {
    }

    public static function from(Hooks $hooks, ?string $app = null): self
    {
        $hostname = (string) config('atp-appview.hosting.hostname');
        $handleDomain = ltrim((string) config('atp-appview.hosting.handle_domain'), '.');

        if ($hostname === '' || $handleDomain === '') {
            throw new HostException('Set ATP_APPVIEW_HOSTING_HOSTNAME and ATP_APPVIEW_HOSTING_HANDLE_DOMAIN first.');
        }

        $app = rtrim($app ?: (string) config('app.url'), '/');
        $appHost = parse_url(str_contains($app, '://') ? $app : "http://{$app}", PHP_URL_HOST) ?: $app;

        $paths = array_map(
            fn (string $method) => str_contains($method, '/') ? '/'.ltrim($method, '/') : "/xrpc/{$method}",
            $hooks->methods(),
        );

        if (array_intersect(['/account/sign-up', '/oauth/authorize'], $paths) !== []) {
            $paths[] = PrefillSignupInvite::SCRIPT_PATH;
        }

        return new self(
            $hostname,
            $handleDomain,
            $app,
            $appHost,
            (string) preg_replace('#^https?://#', '', rtrim((string) config('atp-appview.hosting.local.url'), '/')),
            '/'.trim((string) config('atp-appview.hosting.proxy.path'), '/'),
            $paths,
        );
    }
}
