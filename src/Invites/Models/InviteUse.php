<?php

namespace SocialDept\AtpAppview\Invites\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of an invite code, by the account it let in.
 *
 * @property int $invite_id
 * @property string $did
 * @property string $path
 * @property \Illuminate\Support\Carbon $used_at
 */
class InviteUse extends Model
{
    public const SIGN_IN = 'sign_in';

    public const SIGN_UP = 'sign_up';

    public $timestamps = false;

    protected $table = 'atp_invite_uses';

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.index.connection') ?? parent::getConnectionName();
    }

    protected $casts = ['used_at' => 'datetime'];

    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class);
    }
}
