<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Invite;

/**
 * An invite code let an account in.
 */
class InviteRedeemed
{
    public function __construct(
        public readonly Invite $invite,
        public readonly string $did,
    ) {
    }
}
