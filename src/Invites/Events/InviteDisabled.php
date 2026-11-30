<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Invite;

/**
 * An invite code was disabled, here and on the hosting feature's PDS.
 */
class InviteDisabled
{
    public function __construct(
        public readonly Invite $invite,
    ) {
    }
}
