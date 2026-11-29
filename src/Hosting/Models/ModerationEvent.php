<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One moderation action on an account, a record or a blob, with who or what took it and why.
 *
 * @property int $id
 * @property string $subject_type
 * @property string $subject
 * @property string $did
 * @property string|null $cid
 * @property string $action
 * @property string|null $tag
 * @property string|null $reason
 * @property string|null $causer_type
 * @property string|null $causer_id
 * @property array<string, mixed>|null $meta
 * @property \Illuminate\Support\Carbon $created_at
 */
class ModerationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'atp_host_moderation_events';

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
    ];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.hosting.database.connection') ?? parent::getConnectionName();
    }

    /**
     * Whether a rule took this action, and which one when a class is given.
     */
    public function byRule(?string $rule = null): bool
    {
        return $this->causer_type === 'rule' && ($rule === null || $this->causer_id === $rule);
    }
}
