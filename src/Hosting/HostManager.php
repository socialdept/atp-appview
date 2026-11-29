<?php

namespace SocialDept\AtpAppview\Hosting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Manager;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Labels\Labels;
use SocialDept\AtpAppview\Hosting\Local\AdminClient;
use SocialDept\AtpAppview\Hosting\Local\LocalDriver;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Moderation\Moderation;
use SocialDept\AtpAppview\Hosting\SignUp\Invites;
use SocialDept\AtpAppview\Hosting\SignUp\PendingSignUp;
use SocialDept\AtpAppview\Hosting\SignUp\SignUps;
use SocialDept\AtpAppview\Hosting\Support\EventSource;

/**
 * Picks the driver named in atp-appview.hosting.driver. Other packages register theirs
 * with extend(), and an application switches by changing ATP_APPVIEW_HOSTING_DRIVER.
 *
 * @mixin HostDriver
 */
class HostManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('atp-appview.hosting.driver', 'local');
    }

    public function signUpMode(): SignUpMode
    {
        return SignUpMode::fromConfig($this->config->get('atp-appview.hosting.sign_up.mode', 'managed'));
    }

    /**
     * Starts a sign-up, which ends at the PDS's sign-up page. See PendingSignUp for each mode.
     */
    public function signUp(): PendingSignUp
    {
        return new PendingSignUp(
            $this->driver(),
            $this->invites(),
            $this->signUpMode(),
            (string) $this->config->get('atp-appview.hosting.hostname'),
            (int) $this->config->get('atp-appview.hosting.sign_up.expires_after', 30),
        );
    }

    /**
     * Invites issued ahead of time, for invite-only sign-ups.
     */
    public function invites(): Invites
    {
        return new Invites(
            $this->driver(),
            $this->signUpMode(),
            (int) $this->config->get('atp-appview.hosting.sign_up.invite_expires_after', 60 * 24 * 7),
        );
    }

    /**
     * Links a new account to the user its invite was issued to.
     */
    public function claim(string $did, ?Model $user = null): HostedAccount
    {
        return $this->signUps()->claim($did, $user);
    }

    /**
     * The labelers the operator follows, and their labels on the PDS's accounts and records.
     */
    public function labels(): Labels
    {
        return $this->container->make(Labels::class);
    }

    /**
     * Actions on the PDS's accounts, records and blobs, each one logged.
     */
    public function moderation(): Moderation
    {
        return new Moderation($this);
    }

    public function signUps(): SignUps
    {
        return new SignUps($this->driver(), $this->container->make('events'), $this->signUpMode());
    }

    /**
     * Takes an account down. With events from the proxy, it also fires
     * AccountDeactivated, as the firehose would.
     */
    public function takedown(string $did, ?string $reference = null): void
    {
        $this->driver()->takedown($did, $reference);
        $this->published(['type' => 'account', 'did' => $did, 'active' => false, 'status' => 'takendown']);
    }

    public function restore(string $did): void
    {
        $this->driver()->restore($did);
        $this->published(['type' => 'account', 'did' => $did, 'active' => true, 'status' => null]);
    }

    public function delete(string $did): void
    {
        $this->driver()->delete($did);
        $this->published(['type' => 'account', 'did' => $did, 'active' => false, 'status' => 'deleted']);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function published(array $change): void
    {
        if (EventSource::proxy()) {
            $this->container->make(Changes::class)->handle([$change + ['seq' => null]]);
        }
    }

    protected function createLocalDriver(): HostDriver
    {
        return new LocalDriver($this->container->make(AdminClient::class));
    }
}
