<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * An account that was let in is turned away again.
 */
class AccessRevoked
{
    public function __construct(
        public readonly Access $access,
    ) {
    }
}
