<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use SocialDept\AtpAppview\Invites\Models\Invite as InviteCode;

/**
 * An invite code as the hosting feature sees it: one of the invites
 * feature's codes, kept in atp_invites, with the names hosting code has
 * always used. `did` and `claimed_at` are the first account that used it,
 * and when.
 *
 * @property-read string|null $did
 * @property-read \Illuminate\Support\Carbon|null $claimed_at
 */
class Invite extends InviteCode
{
    public function invitedBy(): MorphTo
    {
        return $this->morphTo('issued_by', 'issued_by_type', 'issued_by_id');
    }

    public function isClaimed(): bool
    {
        return $this->uses > 0;
    }

    public function getDidAttribute(): ?string
    {
        return $this->redemptions()->oldest('id')->value('did');
    }

    public function getClaimedAtAttribute(): ?\Illuminate\Support\Carbon
    {
        $at = $this->redemptions()->oldest('id')->value('used_at');

        return $at === null ? null : \Illuminate\Support\Carbon::parse($at);
    }
}
