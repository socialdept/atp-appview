<?php

namespace SocialDept\AtpAppview\Xrpc\Handlers;

use SocialDept\AtpAppview\Xrpc\XrpcException;
use SocialDept\AtpAppview\Xrpc\XrpcRequest;

/**
 * The account an invite method answers for. A service calling as itself has
 * no invites, so it is refused.
 */
trait ReadsInviteViewer
{
    protected function account(XrpcRequest $request): string
    {
        $viewer = $request->viewer();

        if ($viewer === null || $viewer->isService()) {
            throw new XrpcException('AuthenticationRequired', 'An account is needed for invite codes.', 401);
        }

        return $viewer->did;
    }
}
