<?php

namespace SocialDept\AtpAppview\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool gated()
 * @method static \SocialDept\AtpAppview\Invites\Models\Invite issue(?\Illuminate\Database\Eloquent\Model $by = null, int $uses = 1, ?int $expiresIn = null, ?string $for = null, ?string $owner = null, string $source = 'issued', ?\Illuminate\Database\Eloquent\Model $user = null)
 * @method static \SocialDept\AtpAppview\Invites\Models\Invite|null find(string $code)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access redeem(string $code, string $did, ?string $handle = null, string $path = 'sign_in')
 * @method static bool admits(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access|null turnedAway(string $did, ?string $handle = null)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access admit(string $did, ?\Illuminate\Database\Eloquent\Model $by = null, string $via = 'operator')
 * @method static \Illuminate\Support\Collection admitWaiting(int $count, ?\Illuminate\Database\Eloquent\Model $by = null)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access revoke(string $did, ?\Illuminate\Database\Eloquent\Model $by = null, bool $takedown = false, ?string $reason = null)
 * @method static \Illuminate\Database\Eloquent\Builder waiting()
 * @method static \SocialDept\AtpAppview\Invites\Models\Access|null access(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access recordSignUp(\SocialDept\AtpAppview\Invites\Models\Invite $invite, string $did)
 * @method static \Illuminate\Support\Collection give(string $did, int $count = 1, int $uses = 1, ?\Illuminate\Database\Eloquent\Model $by = null, ?int $expiresIn = null)
 * @method static \Illuminate\Support\Collection of(string $did)
 * @method static int earn(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access allow(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Access deny(string $did)
 * @method static \SocialDept\AtpAppview\Invites\Models\Invite disable(\SocialDept\AtpAppview\Invites\Models\Invite|string $code)
 * @method static int disableHeldBy(string $did)
 * @method static bool ingestsAdmittedOnly()
 * @method static list<string> admittedAmong(array $dids)
 * @method static \SocialDept\AtpAppview\Invites\InviteTree tree(string $did)
 * @method static \SocialDept\AtpAppview\Invites\InviteBranch branch(string $did)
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
