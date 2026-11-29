<?php

namespace SocialDept\AtpAppview\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SocialDept\AtpAppview\Invites\Invites;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behind the invite gate, refuses a signed-in user whose account has no
 * access. For the app's own routes, and its own sign-in in backend mode.
 * Guests pass: signing in is where the gate asks for a code.
 */
class EnsureAdmitted
{
    public function __construct(private readonly Invites $invites)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $did = $request->user()?->getAttribute((string) config('atp-appview.auth.did_column', 'did'));

        if (is_string($did) && ! $this->invites->admits($did)) {
            return $request->expectsJson()
                ? response()->json(['error' => 'InviteRequired', 'message' => 'An invite is needed to use this app.'], 403)
                : abort(403, 'An invite is needed to use this app.');
        }

        return $next($request);
    }
}
