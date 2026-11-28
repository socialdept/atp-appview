<?php

namespace SocialDept\AtpAppview\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SocialDept\AtpAppview\Auth\AccountResolver;
use SocialDept\AtpAppview\Auth\FrontendAuth;
use SocialDept\AtpClient\Auth\AuthorizationServerDiscovery;
use SocialDept\AtpSupport\Facades\Resolver;
use SocialDept\AtpSupport\Identity;
use Throwable;

/**
 * Whether an account signs in here with a password. The browser asks before
 * showing a password field, then signs in at the account's PDS itself, so
 * the password never reaches this server. The account is resolved here,
 * from the DID document, so a browser cannot point a password at another
 * server. A PDS behind an entryway forwards the sign-in, refresh and
 * sign-out there itself.
 */
class PasswordController extends Controller
{
    public function account(Request $request, AccountResolver $accounts, AuthorizationServerDiscovery $discovery): JsonResponse
    {
        $identifier = ltrim(strtolower(trim((string) $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
        ])['identifier'])), '@');

        try {
            $did = Identity::isDid($identifier) ? $identifier : Resolver::handleToDid($identifier);
            $account = $did ? $accounts->host($did) : null;
        } catch (Throwable) {
            $account = null;
        }

        if ($account === null) {
            return response()->json(['message' => 'Could not find that account.'], 422);
        }

        $entryway = $this->entryway($discovery, $account['pds']);

        if (! FrontendAuth::allowsPassword($account['did'], $account['pds'], $entryway)) {
            return response()->json(['password' => false]);
        }

        return response()->json(['password' => true, 'account' => $account + ['entryway' => $entryway]]);
    }

    /**
     * Where the PDS signs its accounts in: its authorization server, which is
     * the PDS itself unless it sits behind an entryway. A PDS that publishes
     * none is its own.
     */
    protected function entryway(AuthorizationServerDiscovery $discovery, string $pds): string
    {
        try {
            return rtrim($discovery->discover($pds)->issuer, '/');
        } catch (Throwable) {
            return $pds;
        }
    }
}
