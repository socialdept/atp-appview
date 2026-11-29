<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An account on the PDS, linked to the application user it belongs to.
 *
 * @property int $id
 * @property string $did
 * @property string|null $handle
 * @property bool $active
 * @property string|null $status
 * @property int|null $invite_id
 */
class HostedAccount extends Model
{
    protected $table = 'atp_host_accounts';

    protected $guarded = [];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.hosting.database.connection') ?? parent::getConnectionName();
    }

    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<Invite, $this>
     */
    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class);
    }
}
