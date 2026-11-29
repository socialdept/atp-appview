<?php

namespace SocialDept\AtpAppview\Xrpc\Handlers;

use SocialDept\AtpAppview\Invites\Invites;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Xrpc\XrpcRequest;

/**
 * Whether the viewer may use the app, how it came in, and whether it may
 * pass codes on. Answers for accounts the gate keeps out too, so a client
 * can show that an account is waiting.
 */
class GetInviteAccessHandler
{
    use ReadsInviteViewer;

    public function __construct(protected Invites $invites)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(XrpcRequest $request): array
    {
        $did = $this->account($request);
        $admitted = $this->invites->admits($did);
        $access = $this->invites->access($did);

        return array_filter([
            'gated' => $this->invites->gated(),
            'state' => $admitted ? Access::ADMITTED : ($access->state ?? 'none'),
            'via' => $access?->via,
            'admittedAt' => $access?->admitted_at?->toIso8601ZuluString(),
            'invitedBy' => $access === null ? null : $this->invites->tree($did)->invitedBy(),
            'invitesAllowed' => $admitted && ($access->invites_allowed ?? true),
        ], fn ($value) => $value !== null);
    }
}
