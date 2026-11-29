<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Events\AccountActivated;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Events\BlobReferenced;
use SocialDept\AtpAppview\Hosting\Events\HandleChanged;
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Events\RecordDeleted;
use SocialDept\AtpAppview\Hosting\Events\RecordUpdated;
use SocialDept\AtpAppview\Hosting\Events\RecordWriting;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;

class ProxyEventsTest extends HostingTestCase
{
    private const PDS = 'http://127.0.0.1:2583/xrpc/';

    private const DID = 'did:plc:alice';

    private static function token(string $did): string
    {
        $part = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return $part(['alg' => 'HS256']).'.'.$part(['sub' => $did, 'scope' => 'com.atproto.access']).'.c2ln';
    }

    private function xrpc(string $method, array $body = [], ?string $did = self::DID)
    {
        return $this->call('POST', "/atp-appview/pds/xrpc/{$method}", [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $did ? 'Bearer '.self::token($did) : null,
        ]), json_encode($body));
    }

    public function test_a_created_record_fires_its_events_with_the_uri_the_pds_chose(): void
    {
        Event::fake([RecordCreated::class, BlobReferenced::class]);
        Http::fake([self::PDS.'com.atproto.repo.createRecord' => Http::response([
            'uri' => 'at://'.self::DID.'/app.bsky.feed.post/3kpost', 'cid' => 'bafypost', 'commit' => ['cid' => 'bafycommit', 'rev' => '3rev'],
        ])]);
        $image = ['$type' => 'blob', 'ref' => ['$link' => 'bafkimage'], 'mimeType' => 'image/jpeg', 'size' => 99];

        $this->xrpc('com.atproto.repo.createRecord', [
            'repo' => self::DID, 'collection' => 'app.bsky.feed.post',
            'record' => ['text' => 'hello', 'embed' => ['images' => [['image' => $image, 'alt' => '']]]],
        ])->assertOk();

        Event::assertDispatched(RecordCreated::class, fn ($e) => $e->uri() === 'at://'.self::DID.'/app.bsky.feed.post/3kpost'
            && $e->cid === 'bafypost' && $e->rev === '3rev' && $e->record['text'] === 'hello' && $e->seq === null);
        Event::assertDispatched(BlobReferenced::class, fn ($e) => $e->cid === 'bafkimage' && $e->uri === 'at://'.self::DID.'/app.bsky.feed.post/3kpost');
    }

    public function test_a_listener_can_refuse_a_write_before_the_pds_sees_it(): void
    {
        Http::fake();
        Event::fake([RecordCreated::class]);
        Event::listen(function (RecordWriting $write) {
            if (str_contains((string) ($write->record['text'] ?? ''), 'buy now')) {
                $write->refuse('This post was not published.');
            }
        });

        $this->xrpc('com.atproto.repo.createRecord', ['repo' => self::DID, 'collection' => 'app.bsky.feed.post', 'record' => ['text' => 'buy now!']])
            ->assertStatus(400)
            ->assertJson(['error' => 'InvalidRequest', 'message' => 'This post was not published.']);

        Http::assertNothingSent();
        Event::assertNotDispatched(RecordCreated::class);
    }

    public function test_a_failed_write_fires_nothing(): void
    {
        Event::fake([RecordCreated::class]);
        Http::fake([self::PDS.'*' => Http::response(['error' => 'InvalidRequest'], 400)]);

        $this->xrpc('com.atproto.repo.createRecord', ['repo' => self::DID, 'collection' => 'app.bsky.feed.post', 'record' => ['text' => 'x']])->assertStatus(400);

        Event::assertNotDispatched(RecordCreated::class);
    }

    public function test_put_record_is_an_update_only_when_the_record_exists(): void
    {
        Event::fake([RecordCreated::class, RecordUpdated::class]);
        Http::fake([
            self::PDS.'com.atproto.repo.getRecord*' => Http::sequence()->push(['error' => 'RecordNotFound'], 400)->push(['uri' => 'x', 'value' => []]),
            self::PDS.'com.atproto.repo.putRecord' => Http::response(['uri' => 'at://'.self::DID.'/app.bsky.actor.profile/self', 'cid' => 'bafyprofile']),
        ]);
        $put = ['repo' => self::DID, 'collection' => 'app.bsky.actor.profile', 'rkey' => 'self', 'record' => ['displayName' => 'Alice']];

        $this->xrpc('com.atproto.repo.putRecord', $put)->assertOk();
        $this->xrpc('com.atproto.repo.putRecord', $put)->assertOk();

        Event::assertDispatchedTimes(RecordCreated::class, 1);
        Event::assertDispatchedTimes(RecordUpdated::class, 1);
    }

    public function test_apply_writes_fires_one_event_per_write_and_a_handle_resolves_to_its_did(): void
    {
        Event::fake([RecordCreated::class, RecordUpdated::class, RecordDeleted::class]);
        HostedAccount::create(['did' => self::DID, 'handle' => 'alice.example.test']);
        Http::fake([self::PDS.'com.atproto.repo.applyWrites' => Http::response([
            'commit' => ['cid' => 'bafycommit', 'rev' => '3rev'],
            'results' => [
                ['$type' => 'com.atproto.repo.applyWrites#createResult', 'uri' => 'at://'.self::DID.'/app.bsky.feed.like/3klike', 'cid' => 'bafylike'],
                ['$type' => 'com.atproto.repo.applyWrites#updateResult', 'uri' => 'at://'.self::DID.'/app.bsky.actor.profile/self', 'cid' => 'bafyprofile'],
                ['$type' => 'com.atproto.repo.applyWrites#deleteResult'],
            ],
        ])]);

        $this->xrpc('com.atproto.repo.applyWrites', ['repo' => 'alice.example.test', 'writes' => [
            ['$type' => 'com.atproto.repo.applyWrites#create', 'collection' => 'app.bsky.feed.like', 'value' => ['subject' => []]],
            ['$type' => 'com.atproto.repo.applyWrites#update', 'collection' => 'app.bsky.actor.profile', 'rkey' => 'self', 'value' => ['displayName' => 'A']],
            ['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'app.bsky.feed.post', 'rkey' => '3kold'],
        ]])->assertOk();

        Event::assertDispatched(RecordCreated::class, fn ($e) => $e->rkey === '3klike' && $e->cid === 'bafylike');
        Event::assertDispatched(RecordUpdated::class, fn ($e) => $e->rkey === 'self');
        Event::assertDispatched(RecordDeleted::class, fn ($e) => $e->did === self::DID && $e->rkey === '3kold');
    }

    public function test_account_changes_people_make_themselves_fire_their_events(): void
    {
        Event::fake([AccountActivated::class, AccountDeactivated::class, HandleChanged::class]);
        Http::fake([self::PDS.'*' => Http::response([])]);
        HostedAccount::create(['did' => self::DID, 'handle' => 'alice.example.test']);

        $this->xrpc('com.atproto.server.deactivateAccount', [])->assertOk();
        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->did === self::DID && $e->status === 'deactivated');
        $this->assertFalse(HostedAccount::sole()->active);

        $this->xrpc('com.atproto.server.activateAccount', [])->assertOk();
        Event::assertDispatched(AccountActivated::class);
        $this->assertTrue(HostedAccount::sole()->active);

        $this->xrpc('com.atproto.identity.updateHandle', ['handle' => 'Ally.example.test'])->assertOk();
        Event::assertDispatched(HandleChanged::class, fn ($e) => $e->previous === 'alice.example.test' && $e->handle === 'ally.example.test');

        $this->xrpc('com.atproto.server.deleteAccount', ['did' => self::DID, 'password' => 'x', 'token' => 'y'], did: null)->assertOk();
        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->status === 'deleted');
    }

    public function test_a_request_without_a_token_or_a_refused_change_fires_nothing(): void
    {
        Event::fake([AccountDeactivated::class]);
        Http::fake([self::PDS.'*' => Http::sequence()->push([])->push(['error' => 'AuthRequired'], 401)]);

        $this->xrpc('com.atproto.server.deactivateAccount', [], did: null)->assertOk();
        $this->xrpc('com.atproto.server.deactivateAccount', [])->assertStatus(401);

        Event::assertNotDispatched(AccountDeactivated::class);
    }

    public function test_admin_actions_fire_the_same_events(): void
    {
        Event::fake([AccountDeactivated::class, AccountActivated::class]);
        $pds = new FakeDriver();
        Host::extend('fake', fn () => $pds);
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');

        Host::takedown(self::DID, 'case-1');
        Host::restore(self::DID);

        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->status === 'takendown');
        Event::assertDispatched(AccountActivated::class);
    }

    public function test_with_events_from_the_firehose_the_proxy_fires_none(): void
    {
        $this->app['config']->set('atp-appview.hosting.events.source', 'firehose');
        Event::fake([AccountDeactivated::class]);
        $pds = new FakeDriver();
        Host::extend('fake', fn () => $pds);
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');

        Host::takedown(self::DID);

        Event::assertNotDispatched(AccountDeactivated::class);
        $this->app['config']->set('atp-appview.hosting.events.source', 'proxy');
        $this->artisan('appview:host:listen')->expectsOutputToContain('Events come from the proxy')->assertFailed();
    }
}
