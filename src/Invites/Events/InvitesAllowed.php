<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * An account may earn and pass on codes again.
 */
class InvitesAllowed
{
    public function __construct(
        public readonly Access $access,
    ) {
    }
}
