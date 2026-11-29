<?php

namespace SocialDept\AtpAppview\Invites\Events;

use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * An account was turned away at the gate for the first time, and is now waiting.
 */
class AccountWaitlisted
{
    public function __construct(
        public readonly Access $access,
    ) {
    }
}
