<?php

namespace SocialDept\AtpAppview\Tests\Feature\Invites;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SocialDept\AtpAppview\AtpAppviewServiceProvider;
use SocialDept\AtpAppview\Facades\Invites;
use SocialDept\AtpAppview\Ingest\Batch;
use SocialDept\AtpAppview\Ingest\Events\RecordAction;
use SocialDept\AtpAppview\Ingest\Events\RecordEvent;
use SocialDept\AtpAppview\Ingest\Pipeline;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Tests\TestCase;
use SocialDept\AtpClient\AtpClientServiceProvider;
use SocialDept\AtpSupport\AtpSupportServiceProvider;

/**
 * The invite tree, acting on a branch of it, and keeping the records of
 * accounts without access out of the index.
 */
class TreeTest extends TestCase
{
    protected const POST = 'com.example.post';

    protected int $id = 0;

    protected function getPackageProviders($app): array
    {
        return [AtpSupportServiceProvider::class, AtpClientServiceProvider::class, AtpAppviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.name', 'Example');
        $app['config']->set('atp-appview.auth.invites.gate', true);
        $app['config']->set('atp-appview.ingest.admin_url', 'http://tap.test');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate')->run();
    }

    /**
     * alice brings in bob and carol, bob brings in dave.
     */
    private function plant(): void
    {
        Invites::admit('did:plc:alice');
        [$forBob, $forCarol] = Invites::give('did:plc:alice', count: 2)->all();
        Invites::redeem($forBob->code, 'did:plc:bob');
        $this->travel(1)->minutes();
        Invites::redeem($forCarol->code, 'did:plc:carol');
        Invites::redeem(Invites::give('did:plc:bob')->first()->code, 'did:plc:dave');
    }

    public function test_the_tree_reads_up_and_down_from_an_account(): void
    {
        $this->plant();

        $dave = Invites::tree('did:plc:dave');
        $this->assertSame('did:plc:bob', $dave->invitedBy());
        $this->assertSame(['did:plc:bob', 'did:plc:alice'], $dave->ancestors());
        $this->assertSame('did:plc:dave', $dave->invite()->redemptions()->sole()->did);

        $alice = Invites::tree('did:plc:alice');
        $this->assertNull($alice->invitedBy());
        $this->assertSame([], $alice->ancestors());
        $this->assertSame(['did:plc:bob', 'did:plc:carol'], $alice->invitees()->pluck('did')->all());
        $this->assertSame(['did:plc:bob', 'did:plc:dave', 'did:plc:carol'], $alice->descendants());
    }

    public function test_a_branch_is_revoked_together_without_its_root_unless_asked(): void
    {
        $this->plant();

        $revoked = Invites::branch('did:plc:bob')->revoke(reason: 'Spam wave');

        $this->assertSame(['did:plc:dave'], $revoked->pluck('did')->all());
        $this->assertTrue(Invites::admits('did:plc:bob'));
        $this->assertFalse(Invites::admits('did:plc:dave'));

        Invites::branch('did:plc:alice')->withRoot()->revoke();
        foreach (['did:plc:alice', 'did:plc:bob', 'did:plc:carol'] as $did) {
            $this->assertSame(Access::REVOKED, Invites::access($did)->state);
        }
    }

    public function test_denying_a_branch_disables_the_codes_everyone_in_it_holds(): void
    {
        $this->plant();
        $held = Invites::give('did:plc:dave', count: 2);

        Invites::branch('did:plc:alice')->deny();

        $this->assertCount(0, Invites::of('did:plc:dave'));
        $this->assertNotNull($held->first()->fresh()->disabled_at);
        $this->assertFalse(Invites::access('did:plc:bob')->invites_allowed);
        $this->assertTrue(Invites::access('did:plc:alice')->invites_allowed);
    }

    public function test_with_ingest_set_to_admitted_records_of_accounts_without_access_are_left_out(): void
    {
        config(['atp-appview.auth.invites.ingest' => 'admitted']);
        Http::fake();
        Invites::admit('did:plc:alice');
        Invites::turnedAway('did:plc:bob');

        $this->indexPost('did:plc:alice', 'a1');
        $this->indexPost('did:plc:bob', 'b1');
        $this->indexPost('did:plc:stranger', 's1');

        $this->assertSame(['did:plc:alice'], DB::table('atp_records')->distinct()->pluck('did')->all());

        // Letting bob in asks Tap for his records again.
        Invites::admit('did:plc:bob');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'tap.test/resync/did:plc:bob'));
    }

    public function test_with_ingest_left_at_all_every_account_is_indexed(): void
    {
        Http::fake();
        $this->indexPost('did:plc:stranger', 's1');

        $this->assertSame(1, DB::table('atp_records')->count());

        Invites::admit('did:plc:stranger');
        Http::assertNothingSent();
    }

    private function indexPost(string $did, string $rkey): void
    {
        Pipeline::fromConfig(app())->run(new Batch([
            new RecordEvent(++$this->id, $did, self::POST, $rkey, RecordAction::Create, "bafy-{$rkey}", '3l2aaaaaaaaaa', ['text' => $rkey], true),
        ]));
    }
}
