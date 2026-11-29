<?php

namespace SocialDept\AtpAppview\Xrpc\Handlers;

use SocialDept\AtpAppview\Invites\Exceptions\InviteRefused;
use SocialDept\AtpAppview\Invites\Invites;
use SocialDept\AtpAppview\Xrpc\XrpcException;
use SocialDept\AtpAppview\Xrpc\XrpcRequest;

/**
 * Redeems a code for the viewer, which lets it in. Takes { code }.
 */
class RedeemInviteCodeHandler
{
    use ReadsInviteViewer;

    public function __construct(protected Invites $invites)
    {
    }

    /**
     * @return array{state: string, via: string}
     */
    public function __invoke(XrpcRequest $request): array
    {
        $did = $this->account($request);
        $code = $request->input()['code'] ?? null;

        if (! is_string($code) || trim($code) === '') {
            throw XrpcException::invalidRequest('The invite code is missing.');
        }

        try {
            $access = $this->invites->redeem($code, $did);
        } catch (InviteRefused $e) {
            throw new XrpcException('InvalidInviteCode', $e->getMessage(), 400);
        }

        return ['state' => $access->state, 'via' => $access->via];
    }
}
