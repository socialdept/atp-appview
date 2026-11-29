<?php

namespace SocialDept\AtpAppview\Hosting\Contracts;

/**
 * A driver that can list every invite code on its PDS, for
 * appview:invites:sync. Kept apart from HostDriver, so a driver without it
 * still works and the sync says it cannot run.
 */
interface ListsInviteCodes
{
    /**
     * One page of codes, in com.atproto.server.defs#inviteCode's shape:
     * code, available, disabled, forAccount, createdBy, createdAt and uses,
     * each use with usedBy and usedAt.
     *
     * @return array{codes: list<array<string, mixed>>, cursor: ?string}
     */
    public function inviteCodes(?string $cursor = null, int $limit = 500): array;
}
