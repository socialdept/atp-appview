<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Invite;

/**
 * An invite code was made.
 */
class InviteIssued
{
    public function __construct(
        public readonly Invite $invite,
    ) {
    }
}
