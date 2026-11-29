<?php

namespace SocialDept\AtpAppview\Hosting\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A labeler the operator follows.
 *
 * @property string $did
 * @property string $endpoint
 * @property string|null $key
 * @property int|null $cursor
 * @property bool|null $wildcards
 */
class Labeler extends Model
{
    protected $table = 'atp_host_labelers';

    protected $primaryKey = 'did';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'cursor' => 'integer',
        'wildcards' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return config('atp-appview.hosting.database.connection') ?? parent::getConnectionName();
    }
}
