<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Exceptions\ClaimRefused;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Hosting\Local\PdsEnvironment;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\User;

class SignUpModesTest extends HostingTestCase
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

        $this->pds = $pds = new FakeDriver();
        Host::extend('fake', fn () => $pds);
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');
    }

    private function mode(string $mode): void
    {
        $this->app['config']->set('atp-appview.hosting.sign_up.mode', $mode);
    }

    public function test_managed_is_the_default(): void
    {
        $this->assertSame(SignUpMode::Managed, Host::signUpMode());
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        $this->mode('invite');

        $this->expectException(HostException::class);
        $this->expectExceptionMessage('one of open, managed, invite-only, closed, not "invite"');

        Host::signUpMode();
    }

    public function test_only_open_lets_the_pds_take_sign_ups_without_a_code(): void
    {
        foreach (['open' => 'false', 'managed' => 'true', 'invite-only' => 'true', 'closed' => 'true'] as $mode => $required) {
            $this->mode($mode);
            $this->app->forgetInstance(PdsEnvironment::class);

            $this->assertSame($required, $this->app->make(PdsEnvironment::class)->toArray()['PDS_INVITE_REQUIRED'], $mode);
        }
    }

    public function test_open_sign_ups_need_no_code_and_claim_any_account(): void
    {
        $this->mode('open');
        $alice = User::create(['name' => 'Alice']);

        $this->assertSame('https://pds.example.test/account/sign-up', Host::signUp()->for($alice)->url());
        $this->assertSame([], $this->pds->issued);

        $this->pds->signUpWith('', 'did:plc:alice', 'alice.example.test');
        $account = Host::claim('did:plc:alice', $alice);

        $this->assertTrue($account->user->is($alice));
        $this->assertNull($account->invite_id);
    }

    public function test_invite_only_sign_ups_need_a_code_someone_issued(): void
    {
        $this->mode('invite-only');
        $admin = User::create(['name' => 'Admin']);
        $alice = User::create(['name' => 'Alice']);

        try {
            Host::signUp()->for($alice)->url();
            $this->fail('An invite-only sign-up went ahead without a code.');
        } catch (SignUpRefused $e) {
            $this->assertSame('Sign-ups need an invite code.', $e->getMessage());
        }

        $this->freezeSecond();
        $invite = Host::invites()->issue(by: $admin);
        $this->assertEquals(now()->addDays(7), $invite->expires_at);
        $this->assertTrue($invite->invitedBy->is($admin));

        $url = Host::signUp()->for($alice)->withCode(" {$invite->code} ")->url();
        $this->assertSame("https://pds.example.test/account/sign-up?invite={$invite->code}", $url);
        $this->assertTrue($invite->fresh()->user->is($alice));
        $this->assertCount(1, $this->pds->issued);

        $this->pds->signUpWith($invite->code, 'did:plc:alice', 'alice.example.test');
        $account = Host::claim('did:plc:alice', $alice);
        $this->assertTrue($account->invite->invitedBy->is($admin));

        $this->expectException(SignUpRefused::class);
        $this->expectExceptionMessage('already been used');

        Host::signUp()->withCode($invite->code)->url();
    }

    public function test_invite_only_refuses_unknown_and_expired_codes(): void
    {
        $this->mode('invite-only');
        $invite = Host::invites()->issue(expiresIn: 5);

        try {
            Host::signUp()->withCode('nope')->url();
            $this->fail('An unknown code was taken.');
        } catch (SignUpRefused $e) {
            $this->assertSame('The invite code does not exist.', $e->getMessage());
        }

        $this->travel(10)->minutes();

        $this->expectException(SignUpRefused::class);
        $this->expectExceptionMessage('has expired');

        Host::signUp()->withCode($invite->code)->url();
    }

    public function test_invite_only_does_not_claim_accounts_made_without_an_invite(): void
    {
        $this->mode('invite-only');
        $this->pds->signUpWith('made-by-hand', 'did:plc:other', 'other.example.test');

        $this->expectException(ClaimRefused::class);

        Host::claim('did:plc:other');
    }

    public function test_managed_sign_ups_can_use_an_issued_invite_too(): void
    {
        $invite = Host::invites()->issue();

        $this->assertStringEndsWith('?invite='.$invite->code, Host::signUp()->withCode($invite->code)->url());
        $this->assertCount(1, $this->pds->issued);
    }

    public function test_closed_refuses_sign_ups_and_invites(): void
    {
        $this->mode('closed');

        try {
            Host::signUp()->redirect();
            $this->fail('A sign-up went ahead while closed.');
        } catch (SignUpRefused $e) {
            $this->assertSame('Sign-ups are closed.', $e->getMessage());
        }

        $this->expectException(SignUpRefused::class);
        $this->expectExceptionMessage('Sign-ups are closed, so invites cannot be issued.');

        Host::invites()->issue();
    }

    public function test_open_mode_issues_no_invites(): void
    {
        $this->mode('open');

        $this->expectException(SignUpRefused::class);
        $this->expectExceptionMessage('Sign-ups are open, so invites cannot be issued.');

        Host::invites()->issue();
    }
}
