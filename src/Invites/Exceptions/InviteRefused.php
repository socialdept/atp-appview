<?php

namespace SocialDept\AtpAppview\Invites\Exceptions;

use RuntimeException;

/**
 * A code that cannot be redeemed. The message can be shown to the person.
 */
class InviteRefused extends RuntimeException
{
    public static function unknown(): self
    {
        return new self('The invite code does not exist.');
    }

    public static function expired(): self
    {
        return new self('The invite code has expired.');
    }

    public static function disabled(): self
    {
        return new self('The invite code is no longer valid.');
    }

    public static function usedUp(): self
    {
        return new self('The invite code has already been used.');
    }

    public static function otherAccount(): self
    {
        return new self('The invite code is for another account.');
    }

    public static function revoked(): self
    {
        return new self('This account cannot sign in here.');
    }
}
