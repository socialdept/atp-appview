<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A label a followed labeler holds on one of the PDS's accounts, or on one of its records.
 *
 * @property int $id
 * @property string $src
 * @property string $uri
 * @property string $did
 * @property string|null $cid
 * @property string $val
 * @property \Illuminate\Support\Carbon $cts
 * @property \Illuminate\Support\Carbon|null $exp
 */
class Label extends Model
{
    protected $table = 'atp_host_labels';

    protected $guarded = [];

    protected $casts = [
        'cts' => 'datetime',
        'exp' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.hosting.database.connection') ?? parent::getConnectionName();
    }

    /**
     * A label on the account itself, not on one of its records.
     */
    public function isOnAccount(): bool
    {
        return $this->uri === $this->did;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('exp')->orWhere('exp', '>', now()));
    }
}
