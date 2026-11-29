<?php

namespace SocialDept\AtpAppview\Invites\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account that has reached the invite gate: waiting, let in, or turned
 * away again, and how it got in.
 *
 * @property string $did
 * @property string|null $handle
 * @property string $state
 * @property string|null $via
 * @property int|null $invite_id
 * @property bool $invites_allowed
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $last_attempt_at
 * @property \Illuminate\Support\Carbon|null $admitted_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class Access extends Model
{
    public const WAITING = 'waiting';

    public const ADMITTED = 'admitted';

    public const REVOKED = 'revoked';

    public const VIA_INVITE = 'invite';

    public const VIA_OPERATOR = 'operator';

    public const VIA_EXISTING = 'existing';

    public const VIA_HOSTED = 'hosted';

    public const VIA_WAITLIST = 'waitlist';

    public $incrementing = false;

    protected $table = 'atp_access';

    protected $primaryKey = 'did';

    protected $keyType = 'string';

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.index.connection') ?? parent::getConnectionName();
    }

    protected $casts = [
        'invites_allowed' => 'boolean',
        'attempts' => 'integer',
        'last_attempt_at' => 'datetime',
        'admitted_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class);
    }

    public function isAdmitted(): bool
    {
        return $this->state === self::ADMITTED;
    }
}
