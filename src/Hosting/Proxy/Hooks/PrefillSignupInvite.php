<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes invite links work on the PDS's own sign-up pages. The pages cannot
 * read the code from their link, so /account/sign-up?invite=CODE, and an
 * OAuth authorize link with &invite=CODE added (a sign-in started with
 * prompt=create), get a small script that fills the field when it appears.
 * An authorize page whose request OAuthSignUpInvites issued an invite for
 * gets that code. The page only runs scripts from its own host, so the script is
 * served from the PDS hostname, at SCRIPT_PATH.
 */
class PrefillSignupInvite extends Hook
{
    public const SCRIPT_PATH = '/@atp-appview/signup-invite.js';

    public function methods(): array
    {
        return ['account/sign-up', 'oauth/authorize'];
    }

    public function __construct(
        private readonly Cache $cache,
    ) {
    }

    public function after(Request $request, Response $response): Response
    {
        $code = $this->code($request);

        if ($code === null
            || $response->getStatusCode() !== 200
            || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        $html = (string) $response->getContent();

        if (! str_contains($html, '</head>')) {
            return $response;
        }

        $script = '<script src="'.self::SCRIPT_PATH.'" data-invite="'.e($code).'"></script>';

        return $this->replaceBody($response, str_replace('</head>', $script.'</head>', $html));
    }

    /**
     * The code from the link, or the one OAuthSignUpInvites issued for this authorize request.
     */
    private function code(Request $request): ?string
    {
        $code = $request->query('invite');

        if (is_string($code) && trim($code) !== '') {
            return trim($code);
        }

        $requestUri = $request->query('request_uri');

        return is_string($requestUri) ? OAuthSignUpInvites::codeFor($this->cache, $requestUri) : null;
    }
}
