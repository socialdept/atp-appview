<?php

namespace SocialDept\AtpAppview\Invites\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An invite code. The row is its only authority: whether it is good, and how
 * many uses it has left.
 *
 * @property int $id
 * @property string $code
 * @property string $source
 * @property string|null $owner_did
 * @property string|null $for_did
 * @property int $max_uses
 * @property int $uses
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $disabled_at
 */
class Invite extends Model
{
    public const ISSUED = 'issued';

    public const GIFT = 'gift';

    public const EARNED = 'earned';

    protected $table = 'atp_invites';

    protected $guarded = [];

    protected $casts = [
        'max_uses' => 'integer',
        'uses' => 'integer',
        'expires_at' => 'datetime',
        'disabled_at' => 'datetime',
    ];

    public function issuedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(InviteUse::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isUsedUp(): bool
    {
        return $this->uses >= $this->max_uses;
    }

    public function usesLeft(): int
    {
        return max(0, $this->max_uses - $this->uses);
    }
}
