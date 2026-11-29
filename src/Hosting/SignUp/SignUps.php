<?php

namespace SocialDept\AtpAppview\Hosting\SignUp;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Enums\Action;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Events\AccountClaimed;
use SocialDept\AtpAppview\Hosting\Exceptions\ClaimRefused;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\Invite;
use SocialDept\AtpAppview\Invites\Invites as InviteCodes;

/**
 * Links new accounts to their users, and retires invites nobody used.
 */
class SignUps
{
    public function __construct(
        private readonly HostDriver $driver,
        private readonly Dispatcher $events,
        private readonly SignUpMode $mode = SignUpMode::Managed,
    ) {
    }

    /**
     * Links an account to the user its invite was issued to. The PDS records
     * which code each account signed up with, so the link is checked there,
     * not taken on trust. Pass the user to also require that it is theirs.
     * In open mode an account without one of the application's invites is
     * linked to the user given.
     */
    public function claim(string $did, ?Model $user = null): HostedAccount
    {
        $existing = HostedAccount::query()->where('did', $did)->first();

        // The firehose may have recorded the account first, linked to nobody. That row is filled in below.
        if ($existing && ($existing->user_id !== null || $existing->invite_id !== null)) {
            if ($user && $existing->user_id === null) {
                // Claimed at sign-up before the application had a user for it, as when users
                // are made at first sign-in. The user it is meant for takes it now.
                $invite = $existing->invite;

                if ($invite && $invite->user_id !== null && ! $this->sameUser($invite, $user)) {
                    throw ClaimRefused::otherUser($did);
                }

                $existing->user()->associate($user)->save();
                $this->events->dispatch(new AccountClaimed($existing));

                return $existing;
            }

            if ($user && ! $this->belongsTo($existing, $user)) {
                throw ClaimRefused::alreadyClaimed($did);
            }

            return $existing;
        }

        $account = $this->driver->account($did) ?? throw ClaimRefused::unknownAccount($did);
        $invite = $account->inviteCode
            ? Invite::query()->where('code', $account->inviteCode)->first()
            : null;

        if (! $invite && $this->mode !== SignUpMode::Open) {
            throw ClaimRefused::noInvite($did);
        }

        if ($invite && $user && $invite->user_id !== null && ! $this->sameUser($invite, $user)) {
            throw ClaimRefused::otherUser($did);
        }

        $hosted = DB::connection((new HostedAccount())->getConnectionName())->transaction(function () use ($account, $invite, $user, $existing) {
            $hosted = $existing ?? new HostedAccount(['did' => $account->did]);
            $hosted->handle = $account->handle;

            if ($invite) {
                $hosted->invite()->associate($invite);
            }

            if ($user) {
                $hosted->user()->associate($user);
            } elseif ($invite?->user_type !== null) {
                $hosted->forceFill(['user_type' => $invite->user_type, 'user_id' => $invite->user_id]);
            }

            $hosted->save();

            return $hosted;
        });

        // The use the PDS accepted, recorded on the code, which also lets the
        // new account in past the invite gate.
        if ($invite) {
            app(InviteCodes::class)->recordSignUp($invite, $account->did);
        }

        $this->events->dispatch(new AccountClaimed($hosted));

        return $hosted;
    }

    /**
     * Disables expired, unclaimed invites on the PDS, so a request that skips
     * the application cannot use them, and forgets ones disabled long ago.
     *
     * @return array{disabled: int, deleted: int}
     */
    public function prune(int $deleteAfterDays): array
    {
        $disabled = 0;

        if ($this->driver->capabilities()->supports(Action::DisableInvites)) {
            Invite::query()->toDisable()->chunkById(100, function ($invites) use (&$disabled) {
                $this->driver->disableInvites($invites->pluck('code')->all());
                Invite::query()->whereKey($invites->modelKeys())->update(['disabled_at' => now()]);
                $disabled += $invites->count();
            });
        }

        // Codes made for one sign-up and never used are forgotten once
        // disabled long enough. Codes someone used stay, as the invite tree.
        $deleted = Invite::query()
            ->where('uses', 0)
            ->whereIn('source', [Invite::SIGNUP, Invite::ISSUED])
            ->whereNotNull('disabled_at')
            ->where('disabled_at', '<=', now()->subDays($deleteAfterDays))
            ->delete();

        return ['disabled' => $disabled, 'deleted' => $deleted];
    }

    private function sameUser(Invite $invite, Model $user): bool
    {
        return $invite->user_type === $user->getMorphClass() && (string) $invite->user_id === (string) $user->getKey();
    }

    private function belongsTo(HostedAccount $account, Model $user): bool
    {
        return $account->user_type === $user->getMorphClass() && (string) $account->user_id === (string) $user->getKey();
    }
}
