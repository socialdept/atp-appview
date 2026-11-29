<?php

namespace SocialDept\AtpAppview\Hosting\SignUp;

use Illuminate\Database\Eloquent\Model;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Hosting\Models\Invite;

/**
 * Invites issued ahead of time, for invite-only sign-ups: by an admin, a support
 * tool, or an existing account inviting a friend.
 */
class Invites
{
    public function __construct(
        private readonly HostDriver $driver,
        private readonly SignUpMode $mode,
        private readonly int $defaultMinutes,
    ) {
    }

    /**
     * Issues one single-use code. `by` is who invited, `for` the user it is meant for, if known.
     */
    public function issue(?Model $by = null, ?int $expiresIn = null, ?Model $for = null): Invite
    {
        if (! in_array($this->mode, [SignUpMode::InviteOnly, SignUpMode::Managed], true)) {
            throw SignUpRefused::noInvites($this->mode);
        }

        $invite = new Invite([
            'code' => $this->driver->issueInvite(),
            'expires_at' => now()->addMinutes(max(1, $expiresIn ?? $this->defaultMinutes)),
        ]);

        if ($by) {
            $invite->invitedBy()->associate($by);
        }

        if ($for) {
            $invite->user()->associate($for);
        }

        $invite->save();

        return $invite;
    }

    /**
     * The invite behind a code a person brought, if it can still be used.
     */
    public function find(string $code): Invite
    {
        $invite = Invite::query()->where('code', trim($code))->first() ?? throw SignUpRefused::unknownCode();

        if ($invite->isClaimed()) {
            throw SignUpRefused::usedCode();
        }

        if ($invite->isExpired() || $invite->disabled_at !== null) {
            throw SignUpRefused::expiredCode();
        }

        return $invite;
    }
}
