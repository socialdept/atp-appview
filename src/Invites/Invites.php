<?php

namespace SocialDept\AtpAppview\Invites;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use SocialDept\AtpAppview\Features\Hosting;
use SocialDept\AtpAppview\Features\Invites as InvitesFeature;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Invites\Events\AccessGranted;
use SocialDept\AtpAppview\Invites\Events\AccessRevoked;
use SocialDept\AtpAppview\Invites\Events\AccountWaitlisted;
use SocialDept\AtpAppview\Invites\Events\InviteIssued;
use SocialDept\AtpAppview\Invites\Events\InviteRedeemed;
use SocialDept\AtpAppview\Invites\Exceptions\InviteRefused;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Invites\Models\Invite;
use SocialDept\AtpAppview\Invites\Models\InviteUse;
use Throwable;

/**
 * Invite codes and the gate they open: which Atmosphere accounts may sign in
 * and call the app as a viewer, how each got in, and who is still waiting.
 */
class Invites
{
    public function __construct(
        private readonly AuthFactory $auth,
    ) {
    }

    /**
     * Whether accounts need access, so the gate applies.
     */
    public function gated(): bool
    {
        return InvitesFeature::on() && (bool) config('atp-appview.invites.gate', false);
    }

    /**
     * Makes a code. Without `owner`, it is the app's own. `for` keeps it to
     * one account, and `expiresIn` is in minutes.
     */
    public function issue(?Model $by = null, int $uses = 1, ?int $expiresIn = null, ?string $for = null, ?string $owner = null, string $source = Invite::ISSUED): Invite
    {
        $invite = new Invite([
            'code' => $this->newCode(),
            'source' => $source,
            'owner_did' => $owner,
            'for_did' => $for,
            'max_uses' => max(1, $uses),
            'expires_at' => $expiresIn === null ? null : CarbonImmutable::now()->addMinutes(max(1, $expiresIn)),
        ]);

        if ($by !== null) {
            $invite->issuedBy()->associate($by);
        }

        $invite->save();
        Event::dispatch(new InviteIssued($invite));

        return $invite;
    }

    /**
     * The code as it stands, if it exists.
     */
    public function find(string $code): ?Invite
    {
        return Invite::query()->where('code', trim($code))->first();
    }

    /**
     * Uses a code for an account and lets it in.
     *
     * @throws InviteRefused When the code cannot be used, or the account was turned away
     */
    public function redeem(string $code, string $did, ?string $handle = null, string $path = InviteUse::SIGN_IN): Access
    {
        if ($this->revoked($did)) {
            throw InviteRefused::revoked();
        }

        [$invite, $access] = DB::connection((new Invite())->getConnectionName())->transaction(function () use ($code, $did, $handle, $path) {
            $invite = Invite::query()->where('code', trim($code))->lockForUpdate()->first() ?? throw InviteRefused::unknown();

            match (true) {
                $invite->disabled_at !== null => throw InviteRefused::disabled(),
                $invite->isExpired() => throw InviteRefused::expired(),
                $invite->isUsedUp() => throw InviteRefused::usedUp(),
                $invite->for_did !== null && $invite->for_did !== $did => throw InviteRefused::otherAccount(),
                default => null,
            };

            $invite->increment('uses');
            InviteUse::query()->create(['invite_id' => $invite->id, 'did' => $did, 'path' => $path, 'used_at' => CarbonImmutable::now()]);

            return [$invite, $this->grant($did, Access::VIA_INVITE, $handle, $invite->id)];
        });

        Event::dispatch(new InviteRedeemed($invite, $did));
        Event::dispatch(new AccessGranted($access));

        return $access;
    }

    /**
     * Whether an account may sign in and act as a viewer. With the gate on,
     * users the app already had and accounts on the hosting feature's PDS
     * are let in the first time they are seen, as config says.
     */
    public function admits(string $did): bool
    {
        if (! $this->gated()) {
            return true;
        }

        $access = Access::query()->find($did);

        if ($access?->state === Access::ADMITTED) {
            return true;
        }

        if ($access?->state === Access::REVOKED) {
            return false;
        }

        $via = match (true) {
            config('atp-appview.invites.admit_hosted', true) && $this->hosted($did) => Access::VIA_HOSTED,
            config('atp-appview.invites.admit_existing', true) && $this->existingUser($did) => Access::VIA_EXISTING,
            default => null,
        };

        if ($via === null) {
            return false;
        }

        Event::dispatch(new AccessGranted($this->grant($did, $via)));

        return true;
    }

    /**
     * Records an account turned away at the gate. The first time, it joins
     * the waitlist.
     */
    public function turnedAway(string $did, ?string $handle = null): ?Access
    {
        if (! config('atp-appview.invites.waitlist', true)) {
            return null;
        }

        $access = Access::query()->find($did);

        if ($access !== null) {
            $access->forceFill([
                'attempts' => $access->attempts + 1,
                'last_attempt_at' => CarbonImmutable::now(),
                ...($handle === null ? [] : ['handle' => $handle]),
            ])->save();

            return $access;
        }

        $access = Access::query()->create([
            'did' => $did,
            'handle' => $handle,
            'state' => Access::WAITING,
            'attempts' => 1,
            'last_attempt_at' => CarbonImmutable::now(),
        ]);

        Event::dispatch(new AccountWaitlisted($access));

        return $access;
    }

    /**
     * Lets an account in without a code.
     */
    public function admit(string $did, ?Model $by = null, string $via = Access::VIA_OPERATOR): Access
    {
        $access = $this->grant($did, $via);
        Event::dispatch(new AccessGranted($access));

        return $access;
    }

    /**
     * The accounts waiting longest, let in.
     *
     * @return Collection<int, Access>
     */
    public function admitWaiting(int $count, ?Model $by = null): Collection
    {
        return $this->waiting()->oldest()->limit(max(0, $count))->get()
            ->map(fn (Access $waiting) => $this->admit($waiting->did, $by, Access::VIA_WAITLIST));
    }

    /**
     * Turns an account away again. With `takedown`, an account on the hosting
     * feature's PDS is also taken down there.
     */
    public function revoke(string $did, ?Model $by = null, bool $takedown = false, ?string $reason = null): Access
    {
        $access = Access::query()->firstOrNew(['did' => $did]);
        $access->forceFill(['state' => Access::REVOKED, 'revoked_at' => CarbonImmutable::now()])->save();

        if ($takedown && $this->hosted($did)) {
            \SocialDept\AtpAppview\Facades\Host::moderation()->account($did)->by($by)->because($reason ?? 'Access revoked')->takedown();
        }

        Event::dispatch(new AccessRevoked($access));

        return $access;
    }

    /**
     * Accounts on the waitlist.
     *
     * @return Builder<Access>
     */
    public function waiting(): Builder
    {
        return Access::query()->where('state', Access::WAITING);
    }

    public function access(string $did): ?Access
    {
        return Access::query()->find($did);
    }

    private function revoked(string $did): bool
    {
        return Access::query()->whereKey($did)->where('state', Access::REVOKED)->exists();
    }

    private function grant(string $did, string $via, ?string $handle = null, ?int $invite = null): Access
    {
        $access = Access::query()->firstOrNew(['did' => $did]);
        $access->forceFill([
            'state' => Access::ADMITTED,
            'via' => $via,
            'admitted_at' => CarbonImmutable::now(),
            'revoked_at' => null,
            ...($invite === null ? [] : ['invite_id' => $invite]),
            ...($handle === null ? [] : ['handle' => $handle]),
        ])->save();

        return $access;
    }

    private function hosted(string $did): bool
    {
        if (! Hosting::on()) {
            return false;
        }

        try {
            return HostedAccount::query()->where('did', $did)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function existingUser(string $did): bool
    {
        $guard = (string) config('atp-appview.auth.session_guard', 'web');
        $provider = config("auth.guards.{$guard}.provider");

        if (! is_string($provider)) {
            return false;
        }

        try {
            return $this->auth->createUserProvider($provider)?->retrieveByCredentials([(string) config('atp-appview.auth.did_column', 'did') => $did]) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function newCode(): string
    {
        $prefix = Str::slug((string) (config('atp-appview.invites.prefix') ?: config('app.name', 'app')));

        do {
            $code = $prefix.'-'.strtolower(Str::random(5)).'-'.strtolower(Str::random(5));
        } while (Invite::query()->where('code', $code)->exists());

        return $code;
    }
}
