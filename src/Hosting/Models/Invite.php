<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A single-use invite code the application issued, for the user it was issued to.
 *
 * @property int $id
 * @property string $code
 * @property \Illuminate\Support\Carbon $expires_at
 * @property string|null $did
 * @property \Illuminate\Support\Carbon|null $claimed_at
 * @property \Illuminate\Support\Carbon|null $disabled_at
 */
class Invite extends Model
{
    protected $table = 'atp_host_invites';

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'claimed_at' => 'datetime',
        'disabled_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.hosting.database.connection') ?? parent::getConnectionName();
    }

    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    public function invitedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isClaimed(): bool
    {
        return $this->claimed_at !== null;
    }

    /**
     * Expired, never claimed, and still usable on the PDS.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToDisable(Builder $query): Builder
    {
        return $query->whereNull('claimed_at')->whereNull('disabled_at')->where('expires_at', '<=', now());
    }
}
