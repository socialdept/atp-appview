<?php

namespace SocialDept\AtpAppview\Invites\Models;

use Illuminate\Database\Eloquent\Builder;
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
 * @property bool $on_pds
 */
class Invite extends Model
{
    public const ISSUED = 'issued';

    public const GIFT = 'gift';

    public const EARNED = 'earned';

    /** Made for one sign-up on the hosting feature's PDS. */
    public const SIGNUP = 'signup';

    protected $table = 'atp_invites';

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.index.connection') ?? parent::getConnectionName();
    }

    protected $casts = [
        'max_uses' => 'integer',
        'uses' => 'integer',
        'expires_at' => 'datetime',
        'disabled_at' => 'datetime',
        'on_pds' => 'boolean',
    ];

    public function issuedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The app user the code is meant for, before they have an account.
     */
    public function user(): MorphTo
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

    public function isAvailable(): bool
    {
        return $this->disabled_at === null && ! $this->isExpired() && ! $this->isUsedUp();
    }

    /**
     * Codes that can still be used.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereNull('disabled_at')
            ->whereColumn('uses', '<', 'max_uses')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * Expired, never used, and still usable on the PDS.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToDisable(Builder $query): Builder
    {
        return $query->where('on_pds', true)->where('uses', 0)->whereNull('disabled_at')->where('expires_at', '<=', now());
    }
}
