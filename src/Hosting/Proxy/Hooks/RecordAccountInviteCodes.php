<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Http\Request;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use SocialDept\AtpAppview\Hosting\SignUp\PdsInviteCodes;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records the codes the PDS lists for an account that the app does not
 * know yet, such as an operator's, so they are checked like the app's own.
 * The answer passes through unchanged.
 */
class RecordAccountInviteCodes extends Hook
{
    public function __construct(private readonly PdsInviteCodes $codes)
    {
    }

    public function methods(): array
    {
        return ['com.atproto.server.getAccountInviteCodes'];
    }

    public function after(Request $request, Response $response): Response
    {
        if (! $response->isSuccessful()) {
            return $response;
        }

        $codes = json_decode((string) $response->getContent(), true)['codes'] ?? null;

        foreach (is_array($codes) ? $codes : [] as $code) {
            try {
                $this->codes->record((array) $code);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }
}
