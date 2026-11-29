<?php

namespace SocialDept\AtpAppview\Tests\Feature\Invites;

use Illuminate\Support\Facades\Event;
use SocialDept\AtpAppview\AtpAppviewServiceProvider;
use SocialDept\AtpAppview\Facades\Invites;
use SocialDept\AtpAppview\Features;
use SocialDept\AtpAppview\Invites\Events\InvitesDenied;
use SocialDept\AtpAppview\Invites\Events\InvitesGiven;
use SocialDept\AtpAppview\Invites\Exceptions\InviteRefused;
use SocialDept\AtpAppview\Invites\Models\Invite;
use SocialDept\AtpAppview\Tests\TestCase;
use SocialDept\AtpClient\AtpClientServiceProvider;
use SocialDept\AtpSupport\AtpSupportServiceProvider;

/**
 * Accounts earning codes on an interval, codes given by an operator, and
 * turning an account's invites off and on again.
 */
class EarningTest extends TestCase
{
    protected const ALICE = 'did:plc:alice';

    protected function getPackageProviders($app): array
    {
        return [AtpSupportServiceProvider::class, AtpClientServiceProvider::class, AtpAppviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.name', 'Example');
        $app['config']->set('atp-appview.features', [Features::invites()]);
        $app['config']->set('atp-appview.invites.gate', true);
        $app['config']->set('atp-appview.invites.earn_every', '14 days');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate')->run();
    }

    public function test_an_account_earns_a_code_per_interval_since_it_was_let_in(): void
    {
        Invites::admit(self::ALICE);
        $this->assertCount(0, Invites::of(self::ALICE));

        $this->travel(30)->days();

        $codes = Invites::of(self::ALICE);
        $this->assertCount(2, $codes);
        $this->assertSame([Invite::EARNED], $codes->pluck('source')->unique()->values()->all());
        $this->assertSame([self::ALICE], $codes->pluck('owner_did')->unique()->values()->all());

        // Reading again makes nothing new until another interval passes.
        $this->assertCount(2, Invites::of(self::ALICE));
    }

    public function test_earning_stops_at_the_open_cap_and_resumes_as_codes_are_used(): void
    {
        Invites::admit(self::ALICE);
        $this->travel(365)->days();

        $codes = Invites::of(self::ALICE);
        $this->assertCount(5, $codes);

        Invites::redeem($codes->first()->code, 'did:plc:bob');

        // One used, so one more is owed and made.
        $this->assertCount(5, Invites::of(self::ALICE));
        $this->assertSame(6, Invite::query()->where('owner_did', self::ALICE)->count());
    }

    public function test_an_account_waiting_or_without_earning_set_earns_nothing(): void
    {
        Invites::turnedAway(self::ALICE);
        $this->travel(30)->days();
        $this->assertCount(0, Invites::of(self::ALICE));

        config(['atp-appview.invites.earn_every' => null]);
        Invites::admit('did:plc:carol');
        $this->travel(30)->days();
        $this->assertCount(0, Invites::of('did:plc:carol'));
    }

    public function test_an_operator_gives_codes_to_an_account(): void
    {
        Event::fake([InvitesGiven::class]);
        config(['atp-appview.invites.earn_every' => null]);
        Invites::admit(self::ALICE);

        $given = Invites::give(self::ALICE, count: 3, uses: 2);

        $this->assertCount(3, $given);
        $this->assertSame([Invite::GIFT], $given->pluck('source')->unique()->values()->all());
        $this->assertSame([2], $given->pluck('max_uses')->unique()->values()->all());
        $this->assertCount(3, Invites::of(self::ALICE));
        Event::assertDispatched(InvitesGiven::class, fn ($e) => $e->did === self::ALICE && $e->invites->count() === 3);
    }

    public function test_denying_an_account_disables_its_codes_and_stops_earning(): void
    {
        Event::fake([InvitesDenied::class]);
        Invites::admit(self::ALICE);
        Invites::give(self::ALICE, count: 2);
        $this->travel(30)->days();
        $this->assertCount(4, Invites::of(self::ALICE));

        Invites::deny(self::ALICE);

        $this->assertCount(0, Invites::of(self::ALICE));
        $this->travel(30)->days();
        $this->assertCount(0, Invites::of(self::ALICE));
        Event::assertDispatched(InvitesDenied::class);

        Invites::allow(self::ALICE);
        $this->assertNotEmpty(Invites::of(self::ALICE));
    }

    public function test_a_code_from_an_account_the_index_has_seen_deleted_is_refused_and_disabled(): void
    {
        Invites::admit(self::ALICE);
        $code = Invites::give(self::ALICE)->first();
        \SocialDept\AtpAppview\Models\Identity::query()->insert(['did' => self::ALICE, 'active' => false, 'status' => 'deleted', 'updated_at' => now()]);

        try {
            Invites::redeem($code->code, 'did:plc:bob');
            $this->fail('The code was redeemed.');
        } catch (InviteRefused $e) {
            $this->assertSame('The invite code is no longer valid.', $e->getMessage());
        }

        $this->assertNotNull($code->fresh()->disabled_at);
    }

    public function test_with_the_gate_off_an_account_earns_from_its_first_read(): void
    {
        config(['atp-appview.invites.gate' => false]);

        $this->assertCount(0, Invites::of(self::ALICE));
        $this->travel(15)->days();

        $this->assertCount(1, Invites::of(self::ALICE));
    }
}
