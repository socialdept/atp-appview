<?php

namespace SocialDept\AtpAppview\Facades;

use Illuminate\Support\Facades\Facade;
use SocialDept\AtpAppview\Hosting\HostManager;

/**
 * @method static \SocialDept\AtpAppview\Hosting\Contracts\HostDriver driver(?string $driver = null)
 * @method static \SocialDept\AtpAppview\Hosting\HostManager extend(string $driver, \Closure $callback)
 * @method static \SocialDept\AtpAppview\Hosting\Enums\SignUpMode signUpMode()
 * @method static \SocialDept\AtpAppview\Hosting\SignUp\PendingSignUp signUp()
 * @method static \SocialDept\AtpAppview\Hosting\SignUp\Invites invites()
 * @method static \SocialDept\AtpAppview\Hosting\Models\HostedAccount claim(string $did, ?\Illuminate\Database\Eloquent\Model $user = null)
 * @method static \SocialDept\AtpAppview\Hosting\SignUp\SignUps signUps()
 * @method static \SocialDept\AtpAppview\Hosting\Labels\Labels labels()
 * @method static \SocialDept\AtpAppview\Hosting\Moderation\Moderation moderation()
 * @method static \SocialDept\AtpAppview\Hosting\Data\Capabilities capabilities()
 * @method static string issueInvite(int $uses = 1, ?string $forAccount = null)
 * @method static void disableInvites(list<string> $codes)
 * @method static \SocialDept\AtpAppview\Hosting\Data\Account|null account(string $did)
 * @method static \SocialDept\AtpAppview\Hosting\Data\AccountPage accounts(?string $cursor = null, int $limit = 100)
 * @method static void takedown(string $did, ?string $reference = null)
 * @method static void restore(string $did)
 * @method static void delete(string $did)
 *
 * @see HostManager
 */
class Host extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return HostManager::class;
    }
}
