<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Data\Capabilities;
use SocialDept\AtpAppview\Hosting\Enums\Action;
use SocialDept\AtpAppview\Hosting\Events\AccountClaimed;
use SocialDept\AtpAppview\Hosting\Exceptions\ClaimRefused;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\Invite;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\User;

class SignUpTest extends HostingTestCase
{
    private FakeDriver $pds;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $this->useDriver(new FakeDriver());
    }

    private function useDriver(FakeDriver $driver): void
    {
        $this->pds = $driver;
        Host::extend('fake', fn () => $driver);
        Host::forgetDrivers();
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');
    }

    public function test_a_sign_up_issues_one_invite_for_the_user_and_links_to_the_pds(): void
    {
        $this->freezeSecond();
        $alice = User::create(['name' => 'Alice']);

        $signUp = Host::signUp()->for($alice);
        $response = $signUp->redirect();

        $this->assertSame('https://pds.example.test/account/sign-up?invite=code-1', $response->getTargetUrl());
        $this->assertSame(['code-1'], $this->pds->issued);

        $invite = Invite::sole();
        $this->assertSame('code-1', $invite->code);
        $this->assertTrue($invite->user->is($alice));
        $this->assertEquals(now()->addMinutes(30), $invite->expires_at);

        // The same sign-up does not issue a second code.
        $signUp->url();
        $this->assertCount(1, $this->pds->issued);
    }

    public function test_the_expiry_can_be_set_per_sign_up(): void
    {
        $this->freezeSecond();

        $invite = Host::signUp()->expiresIn(5)->invite();

        $this->assertEquals(now()->addMinutes(5), $invite->expires_at);
        $this->assertNull($invite->user_id);
    }

    public function test_claiming_links_the_account_to_the_invites_user(): void
    {
        Event::fake([AccountClaimed::class]);
        $alice = User::create(['name' => 'Alice']);
        Host::signUp()->for($alice)->invite();
        $this->pds->signUpWith('code-1', 'did:plc:alice', 'alice.example.test');

        $account = Host::claim('did:plc:alice');

        $this->assertSame('alice.example.test', $account->handle);
        $this->assertTrue($account->user->is($alice));
        $this->assertSame('did:plc:alice', $account->invite->did);
        $this->assertNotNull($account->invite->claimed_at);
        Event::assertDispatched(AccountClaimed::class, fn ($event) => $event->account->is($account));

        // Claiming again returns the same link.
        $this->assertTrue(Host::claim('did:plc:alice', $alice)->is($account));
        Event::assertDispatchedTimes(AccountClaimed::class, 1);
    }

    public function test_an_invite_issued_without_a_user_takes_the_one_claiming(): void
    {
        $bob = User::create(['name' => 'Bob']);
        Host::signUp()->invite();
        $this->pds->signUpWith('code-1', 'did:plc:bob', 'bob.example.test');

        $this->assertTrue(Host::claim('did:plc:bob', $bob)->user->is($bob));
    }

    public function test_an_account_claimed_at_sign_up_takes_its_user_at_first_sign_in(): void
    {
        Event::fake([AccountClaimed::class]);
        Host::signUp()->invite();
        $this->pds->signUpWith('code-1', 'did:plc:alice', 'alice.example.test');
        $this->assertNull(Host::claim('did:plc:alice')->user_id);

        $alice = User::create(['name' => 'Alice']);
        $account = Host::claim('did:plc:alice', $alice);

        $this->assertTrue($account->user->is($alice));
        Event::assertDispatchedTimes(AccountClaimed::class, 2);

        $mallory = User::create(['name' => 'Mallory']);
        $this->expectException(ClaimRefused::class);
        Host::claim('did:plc:alice', $mallory);
    }

    public function test_an_account_from_someone_elses_invite_is_refused(): void
    {
        $alice = User::create(['name' => 'Alice']);
        $mallory = User::create(['name' => 'Mallory']);
        Host::signUp()->for($alice)->invite();
        $this->pds->signUpWith('code-1', 'did:plc:alice', 'alice.example.test');

        $this->expectException(ClaimRefused::class);
        $this->expectExceptionMessage('issued to another user');

        Host::claim('did:plc:alice', $mallory);
    }

    public function test_an_account_already_linked_to_another_user_is_refused(): void
    {
        $alice = User::create(['name' => 'Alice']);
        $mallory = User::create(['name' => 'Mallory']);
        Host::signUp()->for($alice)->invite();
        $this->pds->signUpWith('code-1', 'did:plc:alice', 'alice.example.test');
        Host::claim('did:plc:alice');

        $this->expectException(ClaimRefused::class);
        $this->expectExceptionMessage('already linked');

        Host::claim('did:plc:alice', $mallory);
    }

    public function test_accounts_from_other_codes_or_none_are_refused(): void
    {
        $this->pds->signUpWith('made-by-hand', 'did:plc:other', 'other.example.test');

        try {
            Host::claim('did:plc:other');
            $this->fail('An account from a code the application did not issue was claimed.');
        } catch (ClaimRefused $e) {
            $this->assertStringContainsString('did not sign up with an invite this application issued', $e->getMessage());
        }

        $this->expectException(ClaimRefused::class);
        $this->expectExceptionMessage('has no account on this PDS');

        Host::claim('did:plc:missing');
    }

    public function test_prune_disables_expired_unclaimed_invites_and_forgets_old_ones(): void
    {
        $expired = Host::signUp()->expiresIn(5)->invite();
        $claimed = Host::signUp()->expiresIn(5)->invite();
        $fresh = Host::signUp()->expiresIn(60)->invite();
        $this->pds->signUpWith($claimed->code, 'did:plc:alice', 'alice.example.test');
        Host::claim('did:plc:alice');

        $this->travel(10)->minutes();
        $this->artisan('appview:host:prune')->expectsOutputToContain('Disabled 1 expired invites. Deleted 0 old ones.')->assertSuccessful();

        $this->assertSame([$expired->code], $this->pds->disabled);
        $this->assertNotNull($expired->fresh()->disabled_at);
        $this->assertNull($fresh->fresh()->disabled_at);
        $this->assertNull($claimed->fresh()->disabled_at);

        $this->travel(31)->days();
        $this->artisan('appview:host:prune')->expectsOutputToContain('Deleted 1 old ones.')->assertSuccessful();

        $this->assertNull($expired->fresh());
        $this->assertSame(1, HostedAccount::count());
    }

    public function test_prune_leaves_the_pds_alone_when_the_driver_cannot_disable_invites(): void
    {
        $this->useDriver(new FakeDriver(new Capabilities(Action::IssueInvite)));
        Host::signUp()->expiresIn(1)->invite();
        $this->travel(5)->minutes();

        $this->artisan('appview:host:prune')->expectsOutputToContain('Disabled 0 expired invites.')->assertSuccessful();

        $this->assertSame([], $this->pds->disabled);
    }
}
