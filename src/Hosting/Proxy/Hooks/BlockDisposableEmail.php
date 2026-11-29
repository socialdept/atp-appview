<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use SocialDept\AtpAppview\Hosting\Support\DisposableEmailDomains;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a sign-up or an email change with an address on a disposable
 * email service. The refusal is the reference PDS's own, word for word, so
 * it says nothing a stock PDS would not. The PDS checks only at sign-up,
 * with the list it shipped with. This also covers changing the email later.
 */
class BlockDisposableEmail extends Hook
{
    public function __construct(
        private readonly DisposableEmailDomains $domains,
    ) {
    }

    public function methods(): array
    {
        return ['com.atproto.server.createAccount', 'com.atproto.server.updateEmail', self::SIGN_UP_API];
    }

    public function before(Request $request): ?Response
    {
        $email = $this->body($request)['email'] ?? null;

        if (! is_string($email) || ! $this->domains->matches($email)) {
            return null;
        }

        return $this->refuse($request, 'InvalidRequest', ['error' => 'invalid_request'], 'This email address is not supported, please use a different email.');
    }
}
