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
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Features\Hosting;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Invites\Events\AccessGranted;
use SocialDept\AtpAppview\Invites\Events\AccessRevoked;
use SocialDept\AtpAppview\Invites\Events\AccountWaitlisted;
use SocialDept\AtpAppview\Invites\Events\InviteDisabled;
use SocialDept\AtpAppview\Invites\Events\InviteIssued;
use SocialDept\AtpAppview\Invites\Events\InviteRedeemed;
use SocialDept\AtpAppview\Invites\Events\InvitesAllowed;
use SocialDept\AtpAppview\Invites\Events\InvitesDenied;
use SocialDept\AtpAppview\Invites\Events\InvitesGiven;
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
        return (bool) config('atp-appview.auth.invites.gate', false);
    }

    /**
     * Makes a code. Without `owner`, it is the app's own. `for` keeps it to
     * one account, and `expiresIn` is in minutes.
     */
    public function issue(?Model $by = null, int $uses = 1, ?int $expiresIn = null, ?string $for = null, ?string $owner = null, string $source = Invite::ISSUED, ?Model $user = null): Invite
    {
        $uses = max(1, $uses);
        // With the hosting feature serving a PDS, the PDS makes the code, so
        // it works for a sign-up there too. The row stays the only authority
        // on it. Without a hostname there is no PDS to ask.
        $onPds = Hosting::serving();

        $invite = new Invite([
            'code' => $onPds ? Host::driver()->issueInvite($uses, $owner) : $this->newCode(),
            'source' => $source,
            'owner_did' => $owner,
            'for_did' => $for,
            'max_uses' => $uses,
            'expires_at' => $expiresIn === null ? null : CarbonImmutable::now()->addMinutes(max(1, $expiresIn)),
            'on_pds' => $onPds,
        ]);

        if ($by !== null) {
            $invite->issuedBy()->associate($by);
        }

        if ($user !== null) {
            $invite->user()->associate($user);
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

        // A code from an account that has since been deleted: its codes are
        // disabled now, outside the transaction below, so the refusal does not undo it.
        $held = Invite::query()->where('code', trim($code))->first();

        if ($held !== null && $this->deletedOwner($held)) {
            throw InviteRefused::disabled();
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

        // Its last use spent at sign-in: the PDS copy goes, so the code
        // cannot also make an account there.
        if ($invite->on_pds && $invite->isUsedUp()) {
            $this->disableOnPds([$invite->code]);
        }

        Event::dispatch(new InviteRedeemed($invite, $did));
        Event::dispatch(new AccessGranted($access));

        return $access;
    }

    /**
     * Records a use the hosting PDS has already accepted at sign-up, and lets
     * the new account in. The PDS checked and spent its own copy.
     */
    public function recordSignUp(Invite $invite, string $did): Access
    {
        $access = DB::connection($invite->getConnectionName())->transaction(function () use ($invite, $did) {
            if (! InviteUse::query()->where('invite_id', $invite->id)->where('did', $did)->exists()) {
                Invite::query()->whereKey($invite->id)->increment('uses');
                InviteUse::query()->create(['invite_id' => $invite->id, 'did' => $did, 'path' => InviteUse::SIGN_UP, 'used_at' => CarbonImmutable::now()]);
            }

            return $this->grant($did, Access::VIA_INVITE, null, $invite->id);
        });

        Event::dispatch(new InviteRedeemed($invite->fresh() ?? $invite, $did));
        Event::dispatch(new AccessGranted($access));

        return $access;
    }

    /**
     * Gives an account codes to pass on.
     *
     * @return Collection<int, Invite>
     */
    public function give(string $did, int $count = 1, int $uses = 1, ?Model $by = null, ?int $expiresIn = null): Collection
    {
        $invites = collect(range(1, max(1, $count)))
            ->map(fn () => $this->issue(by: $by, uses: $uses, expiresIn: $expiresIn, owner: $did, source: Invite::GIFT));

        Event::dispatch(new InvitesGiven($did, $invites));

        return $invites;
    }

    /**
     * The codes an account holds and can still pass on. The codes it has
     * earned since the last read are made first.
     *
     * @return Collection<int, Invite>
     */
    public function of(string $did): Collection
    {
        $this->earn($did);

        return Invite::query()->where('owner_did', $did)->available()->oldest('id')->get();
    }

    /**
     * Makes the codes an account has earned so far: one per `earn_every`
     * since it was let in (or since `earn_since`), with at most `max_available`
     * available earned codes at once. Nothing for an account that may not invite.
     *
     * @return int How many were made
     */
    public function earn(string $did): int
    {
        $every = $this->earnEvery();
        $access = $every === null ? null : $this->accessFor($did);

        if ($every === null || $access === null || ! $access->isAdmitted() || ! $access->invites_allowed || $access->admitted_at === null) {
            return 0;
        }

        $since = config('atp-appview.auth.invites.earn_since');
        $from = $since ? CarbonImmutable::parse($since)->max($access->admitted_at) : CarbonImmutable::parse($access->admitted_at);
        $due = (int) floor(max(0, CarbonImmutable::now()->getTimestamp() - $from->getTimestamp()) / $every);

        $earned = Invite::query()->where('owner_did', $did)->where('source', Invite::EARNED);
        $made = (clone $earned)->count();
        $available = (clone $earned)->available()->count();
        $toMake = min($due - $made, max(0, (int) config('atp-appview.auth.invites.max_available', 5) - $available));

        for ($i = 0; $i < $toMake; $i++) {
            $this->issue(owner: $did, source: Invite::EARNED);
        }

        return max(0, $toMake);
    }

    /**
     * Lets an account earn and pass on codes again.
     */
    public function allow(string $did): Access
    {
        $access = Access::query()->firstOrNew(['did' => $did], ['state' => Access::WAITING]);
        $access->forceFill(['invites_allowed' => true])->save();
        Event::dispatch(new InvitesAllowed($access));

        return $access;
    }

    /**
     * Stops an account earning codes, and disables the ones it holds, here
     * and on the hosting PDS.
     */
    public function deny(string $did): Access
    {
        $access = Access::query()->firstOrNew(['did' => $did], ['state' => Access::WAITING]);
        $access->forceFill(['invites_allowed' => false])->save();
        $this->disableHeldBy($did);
        Event::dispatch(new InvitesDenied($access));

        return $access;
    }

    /**
     * Disables every available code an account holds, as when it is deleted. It
     * stays in the tree, with the accounts it brought in.
     *
     * @return int How many were disabled
     */
    /**
     * Disables one code, here and its copy on the hosting feature's PDS, so
     * it can be used neither to sign in nor to sign up. Accounts it already
     * let in keep their access. A code already disabled is left as it was.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when there is no such code
     */
    public function disable(Invite|string $code): Invite
    {
        $invite = $code instanceof Invite ? $code : Invite::query()->where('code', trim($code))->firstOrFail();

        if ($invite->disabled_at !== null) {
            return $invite;
        }

        $invite->forceFill(['disabled_at' => CarbonImmutable::now()])->save();

        if ($invite->on_pds) {
            $this->disableOnPds([$invite->code]);
        }

        Event::dispatch(new InviteDisabled($invite));

        return $invite;
    }

    public function disableHeldBy(string $did): int
    {
        $held = Invite::query()->where('owner_did', $did)->available()->get(['id', 'code', 'on_pds']);

        if ($held->isEmpty()) {
            return 0;
        }

        Invite::query()->whereKey($held->modelKeys())->update(['disabled_at' => CarbonImmutable::now()]);
        $this->disableOnPds($held->where('on_pds', true)->pluck('code')->all());

        return $held->count();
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
            config('atp-appview.auth.invites.admit_hosted', true) && $this->hosted($did) => Access::VIA_HOSTED,
            config('atp-appview.auth.invites.admit_existing', true) && $this->existingUser($did) => Access::VIA_EXISTING,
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
        if (! config('atp-appview.auth.invites.waitlist', true)) {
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

        if ($takedown && Hosting::serving() && $this->hosted($did)) {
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
    /**
     * Whether the index leaves out the records of accounts without access.
     */
    public function ingestsAdmittedOnly(): bool
    {
        return $this->gated() && config('atp-appview.auth.invites.ingest', 'all') === 'admitted';
    }

    /**
     * The accounts among $dids that have access, as admits() answers for
     * each, with one query for those already let in or turned away.
     *
     * @param  array<int, string>  $dids
     * @return list<string>
     */
    public function admittedAmong(array $dids): array
    {
        $dids = array_values(array_unique($dids));

        if (! $this->gated()) {
            return $dids;
        }

        $states = Access::query()->whereIn('did', $dids)->pluck('state', 'did')->all();

        return array_values(array_filter($dids, fn (string $did) => match ($states[$did] ?? null) {
            Access::ADMITTED => true,
            Access::REVOKED, Access::WAITING => false,
            default => $this->admits($did),
        }));
    }

    /**
     * Where an account sits in the invite tree.
     */
    public function tree(string $did): InviteTree
    {
        return new InviteTree($did, Access::query()->find($did));
    }

    /**
     * Everyone an account brought in, to act on together.
     */
    public function branch(string $did): InviteBranch
    {
        return new InviteBranch($this, $did);
    }

    public function waiting(): Builder
    {
        return Access::query()->where('state', Access::WAITING);
    }

    public function access(string $did): ?Access
    {
        return Access::query()->find($did);
    }

    /**
     * The account's access row. One the app lets in without a row yet, as
     * every account is with the gate off, gets one now, so its earning
     * counts from here.
     */
    private function accessFor(string $did): ?Access
    {
        $access = Access::query()->find($did);

        if ($access !== null || ! $this->admits($did)) {
            return $access ?? Access::query()->find($did);
        }

        return $this->grant($did, Access::VIA_EXISTING);
    }

    private function earnEvery(): ?int
    {
        $every = config('atp-appview.auth.invites.earn_every');

        if (! is_string($every) || trim($every) === '') {
            return null;
        }

        $seconds = CarbonImmutable::now()->add($every)->getTimestamp() - CarbonImmutable::now()->getTimestamp();

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Whether the code's holder is an account the index has seen deleted.
     */
    private function deletedOwner(Invite $invite): bool
    {
        if ($invite->owner_did === null) {
            return false;
        }

        try {
            $deleted = \SocialDept\AtpAppview\Models\Identity::query()->whereKey($invite->owner_did)->where('status', 'deleted')->exists();
        } catch (Throwable) {
            return false;
        }

        if ($deleted) {
            $this->disableHeldBy($invite->owner_did);
        }

        return $deleted;
    }

    /**
     * @param  list<string>  $codes
     */
    private function disableOnPds(array $codes): void
    {
        if ($codes === [] || ! Hosting::serving()) {
            return;
        }

        try {
            Host::driver()->disableInvites(array_values($codes));
        } catch (Throwable $e) {
            report($e);
        }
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
        $prefix = Str::slug((string) (config('atp-appview.auth.invites.prefix') ?: config('app.name', 'app')));

        do {
            $code = $prefix.'-'.strtolower(Str::random(5)).'-'.strtolower(Str::random(5));
        } while (Invite::query()->where('code', $code)->exists());

        return $code;
    }
}
