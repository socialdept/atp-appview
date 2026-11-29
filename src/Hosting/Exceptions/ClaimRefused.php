<?php

namespace SocialDept\AtpAppview\Hosting\Exceptions;

/**
 * An account could not be linked to a user: it is not on the PDS, it did not
 * sign up with one of the application's invites, or the invite belongs to
 * someone else.
 */
class ClaimRefused extends HostException
{
    public static function unknownAccount(string $did): self
    {
        return new self("{$did} has no account on this PDS.");
    }

    public static function noInvite(string $did): self
    {
        return new self("{$did} did not sign up with an invite this application issued.");
    }

    public static function otherUser(string $did): self
    {
        return new self("{$did} signed up with an invite issued to another user.");
    }

    public static function alreadyClaimed(string $did): self
    {
        return new self("{$did} is already linked to a user.");
    }
}
