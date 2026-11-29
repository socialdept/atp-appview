<?php

namespace SocialDept\AtpAppview\Hosting\Exceptions;

use SocialDept\AtpAppview\Hosting\Enums\Action;

class UnsupportedAction extends HostException
{
    public static function for(string $driver, Action $action): self
    {
        return new self("The {$driver} driver cannot {$action->value}.");
    }
}
