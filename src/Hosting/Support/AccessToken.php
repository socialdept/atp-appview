<?php

namespace SocialDept\AtpAppview\Hosting\Support;

use Illuminate\Http\Request;

/**
 * The account a request to the PDS was made as, read from its access token.
 * The signature is not checked here: read it only after the PDS has
 * answered the request with success, which means the PDS accepted the token.
 */
final class AccessToken
{
    public static function subject(Request $request): ?string
    {
        $header = (string) $request->headers->get('authorization', '');

        if (! preg_match('/^(?:Bearer|DPoP)\s+([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]*$/', $header, $match)) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($match[2], '-_', '+/'), true), true);
        $subject = is_array($claims) ? ($claims['sub'] ?? null) : null;

        return is_string($subject) && str_starts_with($subject, 'did:') ? $subject : null;
    }
}
