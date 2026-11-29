<?php

namespace SocialDept\AtpAppview\Xrpc\Handlers;

use SocialDept\AtpAppview\Invites\Invites;
use SocialDept\AtpAppview\Invites\Models\Invite;
use SocialDept\AtpAppview\Xrpc\XrpcRequest;

/**
 * The viewer's available codes, making any it has earned first, with who
 * each one has let in so far.
 */
class GetInviteCodesHandler
{
    use ReadsInviteViewer;

    public function __construct(protected Invites $invites)
    {
    }

    /**
     * @return array{codes: list<array<string, mixed>>}
     */
    public function __invoke(XrpcRequest $request): array
    {
        $codes = $this->invites->of($this->account($request));
        $codes->load('redemptions');

        return ['codes' => $codes->map(fn (Invite $invite) => array_filter([
            'code' => $invite->code,
            'source' => $invite->source,
            'available' => $invite->usesLeft(),
            'maxUses' => $invite->max_uses,
            'createdAt' => $invite->created_at?->toIso8601ZuluString(),
            'expiresAt' => $invite->expires_at?->toIso8601ZuluString(),
            'uses' => $invite->redemptions->map(fn ($use) => [
                'usedBy' => $use->did,
                'usedAt' => $use->used_at?->toIso8601ZuluString(),
            ])->values()->all(),
        ], fn ($value) => $value !== null))->values()->all()];
    }
}
