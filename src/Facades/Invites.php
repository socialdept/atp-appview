<?php

namespace SocialDept\AtpAppview\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool gated()
 * @method static \SocialDept\AtpAppview\Invites\Models\Invite issue(?\Illuminate\Database\Eloquent\Model $by = null, int $uses = 1, ?int $expiresIn = null, ?string $for = null, ?string $owner = null, string $source = 'issued')
 * @method static \SocialDept\AtpAppview\Invites\Models\Invite|null find(string $code)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access redeem(string $code, string $did, ?string $handle = null, string $path = 'sign_in')
 * @method static bool admits(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access|null turnedAway(string $did, ?string $handle = null)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access admit(string $did, ?\Illuminate\Database\Eloquent\Model $by = null, string $via = 'operator')
 * @method static \Illuminate\Support\Collection admitWaiting(int $count, ?\Illuminate\Database\Eloquent\Model $by = null)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access revoke(string $did, ?\Illuminate\Database\Eloquent\Model $by = null, bool $takedown = false, ?string $reason = null)
 * @method static \Illuminate\Database\Eloquent\Builder waiting()
 * @method static \SocialDept\AtpAppview\Invites\Models\Access|null access(string $did)
 *
 * @see \SocialDept\AtpAppview\Invites\Invites
 */
class Invites extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \SocialDept\AtpAppview\Invites\Invites::class;
    }
}
