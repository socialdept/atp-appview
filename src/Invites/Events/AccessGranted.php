<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * An account was let in: by a code, an operator, or automatically.
 */
class AccessGranted
{
    public function __construct(
        public readonly Access $access,
    ) {
    }
}
