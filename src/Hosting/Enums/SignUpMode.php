<?php

namespace SocialDept\AtpAppview\Hosting\Enums;

use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * Who can make an account on the PDS.
 */
enum SignUpMode: string
{
    /** Anyone, including scripts that call the PDS directly. */
    case Open = 'open';

    /** Anyone, through the application only. It issues one invite per sign-up. */
    case Managed = 'managed';

    /** Only people someone invited. Codes are issued ahead of time with Host::invites(). */
    case InviteOnly = 'invite-only';

    /** Nobody. Existing accounts keep working. */
    case Closed = 'closed';

    public static function fromConfig(mixed $value): self
    {
        return self::tryFrom((string) $value)
            ?? throw new HostException('atp-appview.hosting.sign_up.mode is one of '.implode(', ', array_column(self::cases(), 'value')).", not \"{$value}\".");
    }

    /**
     * Whether the PDS itself requires an invite code on createAccount.
     */
    public function requiresInvite(): bool
    {
        return $this !== self::Open;
    }
}
