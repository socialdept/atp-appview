<?php

namespace SocialDept\AtpAppview\Hosting\Events;

use SocialDept\AtpAppview\Hosting\Models\HostedAccount;

/**
 * An account that signed up with one of the application's invites is now linked to its user.
 */
class AccountClaimed
{
    public function __construct(
        public readonly HostedAccount $account,
    ) {
    }
}
