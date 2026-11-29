<?php

namespace SocialDept\AtpAppview\Hosting\SignUp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Hosting\Models\Invite;

/**
 * One sign-up, sent to the PDS's sign-up page. What it needs depends on the sign-up mode:
 *
 *     Host::signUp()->for($user)->redirect();                     // open and managed
 *     Host::signUp()->for($user)->withCode($code)->redirect();    // invite-only
 *
 * In managed mode it issues a single-use invite for the sign-up. In invite-only
 * mode it takes the code the person brought and checks it first. Closed mode
 * refuses every sign-up.
 */
class PendingSignUp
{
    private ?Model $user = null;

    private ?string $code = null;

    private int $minutes;

    private ?Invite $invite = null;

    public function __construct(
        private readonly HostDriver $driver,
        private readonly Invites $invites,
        private readonly SignUpMode $mode,
        private readonly string $hostname,
        int $minutes,
    ) {
        $this->minutes = $minutes;
    }

    public function mode(): SignUpMode
    {
        return $this->mode;
    }

    /**
     * The application user the new account will belong to.
     */
    public function for(?Model $user): self
    {
        $this->user = $user;

        return $this;
    }

    /**
     * The code the person brought, for invite-only sign-ups. Managed sign-ups take one too.
     */
    public function withCode(?string $code): self
    {
        $this->code = $code !== null && trim($code) !== '' ? trim($code) : null;
        $this->invite = null;

        return $this;
    }

    /**
     * How long the invite a managed sign-up issues stays valid.
     */
    public function expiresIn(int $minutes): self
    {
        $this->minutes = max(1, $minutes);

        return $this;
    }

    /**
     * The invite this sign-up uses: issued for it in managed mode, the one the
     * person brought in invite-only mode, none in open mode.
     */
    public function invite(): ?Invite
    {
        if ($this->invite) {
            return $this->invite;
        }

        return $this->invite = match ($this->mode) {
            SignUpMode::Closed => throw SignUpRefused::closed(),
            SignUpMode::Open => null,
            SignUpMode::InviteOnly => $this->brought() ?? throw SignUpRefused::codeRequired(),
            SignUpMode::Managed => $this->brought() ?? $this->issue(),
        };
    }

    /**
     * The PDS's sign-up page, with the invite code in the link when there is one.
     */
    public function url(): string
    {
        $url = 'https://'.$this->hostname.'/account/sign-up';
        $invite = $this->invite();

        return $invite ? $url.'?invite='.rawurlencode($invite->code) : $url;
    }

    public function redirect(): RedirectResponse
    {
        return new RedirectResponse($this->url());
    }

    private function brought(): ?Invite
    {
        if ($this->code === null) {
            return null;
        }

        $invite = $this->invites->find($this->code);

        if ($this->user && $invite->user_id === null) {
            $invite->user()->associate($this->user)->save();
        }

        return $invite;
    }

    private function issue(): Invite
    {
        $invite = new Invite([
            'code' => $this->driver->issueInvite(),
            'expires_at' => now()->addMinutes($this->minutes),
        ]);

        if ($this->user) {
            $invite->user()->associate($this->user);
        }

        $invite->save();

        return $invite;
    }
}
