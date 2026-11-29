<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * An account may no longer earn or pass on codes, and its available codes were disabled.
 */
class InvitesDenied
{
    public function __construct(
        public readonly Access $access,
    ) {
    }
}
