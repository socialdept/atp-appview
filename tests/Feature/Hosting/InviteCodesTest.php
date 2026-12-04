<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Facades\Invites;
use SocialDept\AtpAppview\Features\Hosting;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Invites\Models\Invite;
use SocialDept\AtpAppview\Invites\Models\InviteUse;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;

/**
 * The hosting feature's codes are the invites feature's codes: made on the
 * PDS, so one code signs up an account there or signs in an account that
 * already exists, and every use lands in one invite tree.
 */
class InviteCodesTest extends HostingTestCase
{
    private FakeDriver $pds;

    protected function setUp(): void
    {
        parent::setUp();

        $pds = $this->pds = new FakeDriver();
        // The manager binds the closure to itself, so it closes over the driver.
        Host::extend('fake', fn () => $pds);
        Host::forgetDrivers();
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');
    }

    public function test_a_sign_up_code_is_made_on_the_pds_and_kept_with_the_others(): void
    {
        $invite = Host::signUp()->invite();

        $this->assertSame('code-1', $invite->code);
        $row = Invite::query()->sole();
        $this->assertSame(Invite::SIGNUP, $row->source);
        $this->assertTrue($row->on_pds);
        $this->assertSame([[1, null]], $this->pds->issuedFor);
    }

    public function test_claiming_records_the_sign_up_and_lets_the_account_in(): void
    {
        $code = Host::signUp()->invite()->code;
        $this->pds->signUpWith($code, 'did:plc:alice', 'alice.example.test');

        Host::claim('did:plc:alice');

        $use = InviteUse::query()->sole();
        $this->assertSame('did:plc:alice', $use->did);
        $this->assertSame(InviteUse::SIGN_UP, $use->path);
        $this->assertSame(1, Invite::query()->sole()->uses);
        $this->assertSame(Access::VIA_INVITE, Invites::access('did:plc:alice')->via);

        // The hosting names still read from the shared row.
        $hosted = HostedAccount::query()->where('did', 'did:plc:alice')->sole();
        $this->assertSame('did:plc:alice', $hosted->invite->did);
        $this->assertTrue($hosted->invite->isClaimed());

        // Claiming again records nothing more.
        Host::claim('did:plc:alice');
        $this->assertSame(1, InviteUse::query()->count());
    }

    public function test_a_code_is_made_here_when_no_pds_hostname_is_set(): void
    {
        $this->app['config']->set('atp-appview.hosting.hostname', '');

        $invite = Invites::issue();

        $this->assertFalse($invite->on_pds);
        $this->assertSame([], $this->pds->issuedFor);
        $this->assertFalse(Hosting::serving());
        $this->assertTrue(Hosting::on());
    }

    public function test_a_pds_code_spent_at_sign_in_is_disabled_on_the_pds(): void
    {
        $invite = Invites::issue(uses: 2);
        $this->assertTrue($invite->on_pds);

        Invites::redeem($invite->code, 'did:plc:bob');
        $this->assertSame([], $this->pds->disabled);

        Invites::redeem($invite->code, 'did:plc:carol');
        $this->assertSame([$invite->code], $this->pds->disabled);
    }

    public function test_one_code_is_disabled_here_and_on_the_pds(): void
    {
        Event::fake([\SocialDept\AtpAppview\Invites\Events\InviteDisabled::class]);
        $invite = Invites::issue(uses: 2);
        Invites::redeem($invite->code, 'did:plc:bob');

        $disabled = Invites::disable($invite->code);

        $this->assertNotNull($disabled->disabled_at);
        $this->assertSame([$invite->code], $this->pds->disabled);
        $this->assertSame(Access::ADMITTED, Invites::access('did:plc:bob')->state);
        Event::assertDispatchedTimes(\SocialDept\AtpAppview\Invites\Events\InviteDisabled::class, 1);

        // Disabling it again changes nothing.
        Invites::disable($disabled);
        $this->assertSame([$invite->code], $this->pds->disabled);
        Event::assertDispatchedTimes(\SocialDept\AtpAppview\Invites\Events\InviteDisabled::class, 1);

        $this->expectException(\SocialDept\AtpAppview\Invites\Exceptions\InviteRefused::class);
        Invites::redeem($invite->code, 'did:plc:carol');
    }

    public function test_codes_given_to_an_account_belong_to_it_on_the_pds(): void
    {
        Invites::give('did:plc:alice', count: 2, uses: 3);

        $this->assertSame([[3, 'did:plc:alice'], [3, 'did:plc:alice']], $this->pds->issuedFor);
    }

    public function test_a_deleted_hosted_account_keeps_its_place_and_loses_its_available_codes(): void
    {
        $given = Invites::give('did:plc:alice', count: 2);
        Invites::redeem($given->first()->code, 'did:plc:bob');

        Event::dispatch(new AccountDeactivated('did:plc:alice', false, 'deleted', null));

        $this->assertNotNull($given->last()->fresh()->disabled_at);
        $this->assertSame([$given->first()->code, $given->last()->code], $this->pds->disabled);
        // Bob still came in through alice's code.
        $this->assertSame($given->first()->id, Invites::access('did:plc:bob')->invite_id);
    }

    private function pdsCode(string $code, string $for, string $by, int $available, array $usedBy = [], bool $disabled = false): array
    {
        return [
            'code' => $code, 'available' => $available, 'disabled' => $disabled, 'forAccount' => $for, 'createdBy' => $by,
            'createdAt' => '2026-11-01T00:00:00.000Z',
            'uses' => array_map(fn ($did) => ['usedBy' => $did, 'usedAt' => '2026-11-02T00:00:00.000Z'], $usedBy),
        ];
    }

    public function test_the_sync_records_codes_made_on_the_pds_without_the_app(): void
    {
        $known = Invites::issue();
        Invites::revoke('did:plc:revoked');
        $this->pds->codes = [
            $this->pdsCode($known->code, 'admin', 'admin', 1),
            $this->pdsCode('pdsadmin-1', 'admin', 'admin', 1, ['did:plc:bob', 'did:plc:revoked']),
            $this->pdsCode('gift-1', 'did:plc:alice', 'admin', 2),
            $this->pdsCode('earned-1', 'did:plc:alice', 'did:plc:alice', 0, ['did:plc:carol']),
            $this->pdsCode('off-1', 'did:plc:alice', 'admin', 1, disabled: true),
        ];

        $this->artisan('appview:invites:sync')
            ->expectsOutputToContain('Read 5 codes from the PDS and recorded 4 the app did not have.')
            ->assertSuccessful();

        $operator = Invite::query()->where('code', 'pdsadmin-1')->sole();
        $this->assertSame([Invite::ISSUED, null, 3, 2, true], [$operator->source, $operator->owner_did, $operator->max_uses, $operator->uses, $operator->on_pds]);
        $this->assertSame($operator->id, Invites::access('did:plc:bob')->invite_id);
        $this->assertSame(Access::REVOKED, Invites::access('did:plc:revoked')->state);

        $this->assertSame(Invite::GIFT, Invite::query()->where('code', 'gift-1')->value('source'));
        $this->assertSame(['did:plc:alice'], Invites::tree('did:plc:carol')->ancestors());
        $this->assertSame(Invite::EARNED, Invite::query()->where('code', 'earned-1')->value('source'));
        $this->assertNotNull(Invite::query()->where('code', 'off-1')->value('disabled_at'));

        // A second run finds nothing new.
        $this->artisan('appview:invites:sync')->expectsOutputToContain('recorded 0')->assertSuccessful();
    }

    public function test_codes_the_pds_lists_for_an_account_are_recorded_on_the_way_through(): void
    {
        Http::fake(['pds.example.test/*' => Http::response(['codes' => [$this->pdsCode('listed-1', 'did:plc:alice', 'admin', 1)]])]);
        $this->app['config']->set('atp-appview.hosting.local.url', 'http://pds.example.test');

        $this->call('GET', '/atp-appview/pds/xrpc/com.atproto.server.getAccountInviteCodes')->assertOk()->assertJsonPath('codes.0.code', 'listed-1');

        $this->assertSame('did:plc:alice', Invite::query()->where('code', 'listed-1')->value('owner_did'));
    }

    public function test_revoking_a_branch_with_takedown_takes_down_its_hosted_accounts(): void
    {
        $code = Invites::give('did:plc:alice')->first()->code;
        $this->pds->signUpWith($code, 'did:plc:bob', 'bob.example.test');
        Host::claim('did:plc:bob');
        Invites::redeem(Invites::give('did:plc:alice')->first()->code, 'did:plc:elsewhere');

        Invites::branch('did:plc:alice')->revoke(reason: 'Spam wave', takedown: true);

        $this->assertSame([['account', 'did:plc:bob', true]], $this->pds->subjects);
        $this->assertSame(Access::REVOKED, Invites::access('did:plc:elsewhere')->state);
    }

    public function test_denying_invites_from_moderation_is_logged(): void
    {
        Invites::admit('did:plc:alice');
        Invites::give('did:plc:alice');

        $event = Host::moderation()->account('did:plc:alice')->because('Codes sold')->denyInvites();

        $this->assertSame(['deny_invites', 'Codes sold'], [$event->action, $event->reason]);
        $this->assertCount(0, Invites::of('did:plc:alice'));
        $this->assertSame('allow_invites', Host::moderation()->account('did:plc:alice')->allowInvites()->action);
    }

    public function test_the_old_hosting_invites_move_into_the_shared_tables(): void
    {
        $move = require __DIR__.'/../../../database/migrations/hosting/2026_11_30_000002_move_atp_host_invites_into_atp_invites.php';
        $move->down();

        DB::table('atp_host_invites')->insert([
            ['id' => 7, 'code' => 'old-claimed', 'expires_at' => now(), 'did' => 'did:plc:alice', 'claimed_at' => now()->subDay(), 'invited_by_type' => null, 'invited_by_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 8, 'code' => 'old-open', 'expires_at' => now()->addDay(), 'did' => null, 'claimed_at' => null, 'invited_by_type' => 'App\\Models\\User', 'invited_by_id' => 5, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('atp_host_accounts')->insert(['did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'invite_id' => 7, 'created_at' => now(), 'updated_at' => now()]);

        $move->up();

        $this->assertFalse(Schema::hasTable('atp_host_invites'));
        $claimed = Invite::query()->where('code', 'old-claimed')->sole();
        $this->assertSame([Invite::SIGNUP, 1, true], [$claimed->source, $claimed->uses, $claimed->on_pds]);
        $this->assertSame('did:plc:alice', InviteUse::query()->where('invite_id', $claimed->id)->value('did'));
        $this->assertSame(Access::ADMITTED, Invites::access('did:plc:alice')->state);
        $this->assertSame($claimed->id, HostedAccount::query()->where('did', 'did:plc:alice')->value('invite_id'));
        $this->assertSame(Invite::ISSUED, Invite::query()->where('code', 'old-open')->value('source'));
    }
}
