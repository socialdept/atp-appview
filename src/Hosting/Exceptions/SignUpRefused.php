<?php

namespace SocialDept\AtpAppview\Hosting\Exceptions;

use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;

/**
 * A sign-up or an invite the current sign-up mode does not allow.
 */
class SignUpRefused extends HostException
{
    public static function closed(): self
    {
        return new self('Sign-ups are closed.');
    }

    public static function codeRequired(): self
    {
        return new self('Sign-ups need an invite code.');
    }

    public static function unknownCode(): self
    {
        return new self('The invite code does not exist.');
    }

    public static function expiredCode(): self
    {
        return new self('The invite code has expired.');
    }

    public static function usedCode(): self
    {
        return new self('The invite code has already been used.');
    }

    public static function noInvites(SignUpMode $mode): self
    {
        return new self("Sign-ups are {$mode->value}, so invites cannot be issued.");
    }
}
