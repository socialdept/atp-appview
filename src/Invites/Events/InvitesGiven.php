<?php

namespace SocialDept\AtpAppview\Invites\Events;

use Illuminate\Support\Collection;
use SocialDept\AtpAppview\Invites\Models\Invite;

/**
 * An account was given codes to pass on.
 */
class InvitesGiven
{
    public function __construct(
        public readonly string $did,
        /** @var \Illuminate\Support\Collection<int, Invite> */
        public readonly Collection $invites,
    ) {
    }
}
