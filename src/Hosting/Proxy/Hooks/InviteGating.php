<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Exceptions\ClaimRefused;
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the sign-up mode to createAccount before the PDS sees it: in
 * managed and invite-only modes the code must be one the application issued,
 * unexpired and unused, and closed mode refuses every sign-up. Once the PDS
 * makes the account, it is claimed for the user the invite was issued to.
 */
class InviteGating extends Hook
{
    public function __construct(
        private readonly HostManager $host,
    ) {
    }

    public function methods(): array
    {
        return ['com.atproto.server.createAccount', self::SIGN_UP_API];
    }

    public function before(Request $request): ?Response
    {
        $mode = $this->host->signUpMode();

        if ($mode === SignUpMode::Open) {
            return null;
        }

        if ($mode === SignUpMode::Closed) {
            return $this->refuse($request, 'InvalidInviteCode', ['error' => 'invalid_request'], SignUpRefused::closed()->getMessage());
        }

        $code = $this->body($request)['inviteCode'] ?? null;

        if (! is_string($code) || trim($code) === '') {
            return $this->refuse($request, 'InvalidInviteCode', ['error' => 'invalid_request'], SignUpRefused::codeRequired()->getMessage());
        }

        try {
            $this->host->invites()->find($code);
        } catch (SignUpRefused $e) {
            return $this->refuse($request, 'InvalidInviteCode', ['error' => 'invalid_request'], $e->getMessage());
        }

        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        if (! $response->isSuccessful()) {
            return $response;
        }

        $answer = json_decode((string) $response->getContent(), true);
        // createAccount answers with did, the sign-up pages with account.did (account.sub in older PDS releases).
        $did = $answer['did'] ?? $answer['account']['did'] ?? $answer['account']['sub'] ?? null;

        if (! is_string($did)) {
            return $response;
        }

        try {
            $this->host->claim($did);
        } catch (ClaimRefused $e) {
            // The account exists either way. Open sign-ups without an invite end up here too.
            Log::info('atp-appview did not claim a new account at sign-up.', ['did' => $did, 'reason' => $e->getMessage()]);
        }

        return $response;
    }
}
