<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting\Integration;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Events\AccountActivated;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Events\BlobReferenced;
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Local\DockerRunner;
use SocialDept\AtpAppview\Tests\Feature\Hosting\HostingTestCase;

/**
 * Runs the reference PDS in Docker with appview:host:serve and drives it through the
 * local driver. Needs Docker and a PLC directory the container can reach:
 *
 *   ATP_APPVIEW_HOSTING_TEST_PLC_URL=http://host.docker.internal:7100 vendor/bin/phpunit --group integration
 */
#[Group('integration')]
class LocalPdsTest extends HostingTestCase
{
    private const PORT = 2599;

    private string $container;

    protected function setUp(): void
    {
        if (! getenv('ATP_APPVIEW_HOSTING_TEST_PLC_URL')) {
            $this->markTestSkipped('Set ATP_APPVIEW_HOSTING_TEST_PLC_URL to a PLC directory the PDS container can reach.');
        }

        $this->container = 'atp-appview-hosting-test-'.bin2hex(random_bytes(3));

        parent::setUp();
    }

    protected function runsRealProcesses(): bool
    {
        return true;
    }

    protected function tearDown(): void
    {
        // Unset when the test was skipped before starting a container.
        if (isset($this->container)) {
            exec('docker rm -f '.escapeshellarg($this->container).' 2>/dev/null');
        }

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('atp-appview.hosting.hostname', 'pds.atp-appview.hosting.test');
        $app['config']->set('atp-appview.hosting.handle_domain', 'atp-appview.hosting.test');
        $app['config']->set('atp-appview.hosting.local.url', 'http://127.0.0.1:'.self::PORT);
        $app['config']->set('atp-appview.hosting.local.port', self::PORT);
        $app['config']->set('atp-appview.hosting.local.container', $this->container);
        $app['config']->set('atp-appview.hosting.local.plc_url', getenv('ATP_APPVIEW_HOSTING_TEST_PLC_URL'));
        $app['config']->set('atp-appview.hosting.local.crawlers', []);
        $app['config']->set('atp-appview.hosting.local.dev_mode', true);
    }

    public function test_the_local_driver_runs_a_real_pds(): void
    {
        $this->artisan('appview:host:serve', ['--detach' => true])->assertSuccessful();
        $this->waitForThePds();

        $this->assertTrue($this->app->make(DockerRunner::class)->isRunning());
        $this->assertSame([], Host::accounts()->accounts);

        // Sign-up needs an invite: without one the PDS refuses.
        $handle = 't'.bin2hex(random_bytes(3)).'.atp-appview.hosting.test';
        $refused = $this->createAccount($handle, null);
        $this->assertSame(400, $refused->status());
        $this->assertSame('InvalidInviteCode', $refused->json('error'));

        // The reference PDS reserves common names itself.
        $reserved = $this->createAccount('admin.atp-appview.hosting.test', Host::issueInvite());
        $this->assertSame('HandleNotAvailable', $reserved->json('error'));

        $code = Host::issueInvite();
        $created = $this->createAccount($handle, $code);
        $this->assertTrue($created->successful(), $created->body());
        $did = $created->json('did');

        // A single-use code cannot sign up a second account.
        $this->assertSame('InvalidInviteCode', $this->createAccount('u'.$handle, $code)->json('error'));

        $account = Host::account($did);
        $this->assertSame($handle, $account->handle);
        $this->assertSame($code, $account->inviteCode);
        $this->assertTrue($account->active);
        $this->assertNotNull($account->createdAt);

        $page = Host::accounts();
        $this->assertSame([$did], array_map(fn ($a) => $a->did, $page->accounts));
        $this->assertFalse($page->hasMore());

        Host::takedown($did, 'integration-test');
        $this->assertTrue(Host::account($did)->isTakenDown());
        $this->assertFalse(Host::account($did)->active);

        Host::restore($did);
        $this->assertNull(Host::account($did)->status);
        $this->assertTrue(Host::account($did)->active);

        $unused = Host::issueInvite();
        Host::disableInvites([$unused]);
        $this->assertSame('InvalidInviteCode', $this->createAccount('v'.$handle, $unused)->json('error'));

        // The sign-up flow: an invite recorded for the sign-up, the account claimed from it.
        $signUp = Host::signUp()->expiresIn(5);
        $this->assertStringStartsWith('https://pds.atp-appview.hosting.test/account/sign-up?invite=', $signUp->url());
        $second = 's'.$handle;
        $secondDid = $this->createAccount($second, $signUp->invite()->code)->json('did');
        $this->assertNotNull($secondDid);
        $claimed = Host::claim($secondDid);
        $this->assertSame($second, $claimed->handle);

        // An invite left unused is disabled on the PDS once it expires.
        $abandoned = Host::signUp()->expiresIn(5)->invite();
        $this->travel(10)->minutes();
        $this->artisan('appview:host:prune')->expectsOutputToContain('Disabled 1 expired invites.')->assertSuccessful();
        $this->assertSame('InvalidInviteCode', $this->createAccount('w'.$handle, $abandoned->code)->json('error'));
        $this->travelBack();

        // Through the proxy: the hook refuses an expired code itself, and claims a good sign-up at once.
        $expired = Host::signUp()->expiresIn(5)->invite();
        $this->travel(10)->minutes();
        $this->postJson('/atp-appview/pds/xrpc/com.atproto.server.createAccount', $this->signUpBody('x'.$handle, $expired->code))
            ->assertStatus(400)
            ->assertJson(['error' => 'InvalidInviteCode', 'message' => 'The invite code has expired.']);
        $this->travelBack();

        $proxied = Host::signUp()->invite();
        $third = $this->postJson('/atp-appview/pds/xrpc/com.atproto.server.createAccount', $this->signUpBody('p'.$handle, $proxied->code))->assertOk();
        $thirdDid = $third->json('did');

        // Something for the firehose to carry: a post, and a profile with an avatar blob.
        $pds = fn () => Http::baseUrl('http://127.0.0.1:'.self::PORT.'/xrpc/')->withToken($third->json('accessJwt'));
        $blob = $pds()->withBody(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg=='), 'image/png')
            ->post('com.atproto.repo.uploadBlob')->throw()->json('blob');
        $pds()->post('com.atproto.repo.createRecord', ['repo' => $thirdDid, 'collection' => 'app.bsky.feed.post', 'record' => [
            '$type' => 'app.bsky.feed.post', 'text' => 'Hello from atp-appview', 'createdAt' => now()->toIso8601ZuluString(),
        ]])->throw();
        $pds()->post('com.atproto.repo.putRecord', ['repo' => $thirdDid, 'collection' => 'app.bsky.actor.profile', 'rkey' => 'self', 'record' => [
            '$type' => 'app.bsky.actor.profile', 'displayName' => 'P', 'avatar' => $blob,
        ]])->throw();
        $this->assertSame('p'.$handle, \SocialDept\AtpAppview\Hosting\Models\HostedAccount::query()->where('did', $thirdDid)->value('handle'));

        // The PDS's own sign-up page, with the script that fills the code.
        // The page only answers a browser navigation, so the request carries the headers a browser sends.
        $page = $this->get('/atp-appview/pds/account/sign-up?invite='.$proxied->code, [
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Site' => 'none',
            'Accept' => 'text/html',
        ]);
        $page->assertOk()->assertSee('<script src="/@atp-appview/signup-invite.js" data-invite="'.$proxied->code.'"></script></head>', false);

        // The page's own sign-up, as its form posts it: the same checks apply, and the account is claimed.
        $csrf = collect($page->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'csrf-token');
        $this->assertNotNull($csrf, 'The sign-up page set no csrf-token cookie.');
        // As a browser sends them: a Cookie header, which the proxy passes on.
        $cookies = collect($page->headers->getCookies())->map(fn ($c) => $c->getName().'='.$c->getValue())->implode('; ');
        $api = fn (array $body) => $this->withHeaders([
                'Cookie' => $cookies,
                'Origin' => 'https://pds.atp-appview.hosting.test',
                'Referer' => 'https://pds.atp-appview.hosting.test/account/sign-up',
                'Sec-Fetch-Mode' => 'same-origin',
                'Sec-Fetch-Site' => 'same-origin',
                'Sec-Fetch-Dest' => 'empty',
                'X-CSRF-Token' => $csrf->getValue(),
            ])
            ->postJson('/atp-appview/pds/@atproto/oauth-provider/~api/sign-up', $body + ['locale' => 'en', 'password' => 'integration-test-password']);
        $api(['handle' => 'u'.$handle, 'email' => 'u@mailinator.com', 'inviteCode' => Host::signUp()->invite()->code])
            ->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        $pageInvite = Host::signUp()->invite();
        $signedUp = $api(['handle' => 'q'.$handle, 'email' => 'q-'.str_replace('.', '-', $handle).'@example.com', 'inviteCode' => $pageInvite->code]);
        $this->assertTrue($signedUp->isSuccessful(), $signedUp->getContent());
        $pageDid = $signedUp->json('account.did');
        $this->assertSame('q'.$handle, \SocialDept\AtpAppview\Hosting\Models\HostedAccount::query()->where('did', $pageDid)->value('handle'));
        $this->assertSame($pageDid, $pageInvite->fresh()->did);
        Host::delete($pageDid);

        // Events from the proxy, the default: a write through it fires as it happens, and a listener can refuse one.
        Event::fake([RecordCreated::class]);
        Event::listen(function (\SocialDept\AtpAppview\Hosting\Events\RecordWriting $write) {
            if (($write->record['text'] ?? null) === 'spam') {
                $write->refuse('This post was not published.');
            }
        });
        $post = fn (string $text) => $this->withToken($third->json('accessJwt'))->postJson('/atp-appview/pds/xrpc/com.atproto.repo.createRecord', [
            'repo' => $thirdDid, 'collection' => 'app.bsky.feed.post',
            'record' => ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => now()->toIso8601ZuluString()],
        ]);
        $uri = $post('Through the proxy')->assertOk()->json('uri');
        Event::assertDispatched(RecordCreated::class, fn ($e) => $e->uri() === $uri && $e->record['text'] === 'Through the proxy');
        $post('spam')->assertStatus(400)->assertJson(['message' => 'This post was not published.']);
        $texts = array_column(array_column(Http::get('http://127.0.0.1:'.self::PORT.'/xrpc/com.atproto.repo.listRecords', ['repo' => $thirdDid, 'collection' => 'app.bsky.feed.post'])->json('records'), 'value'), 'text');
        $this->assertEqualsCanonicalizing(['Hello from atp-appview', 'Through the proxy'], $texts);

        // Moderation on one record and one blob: the PDS hides them, and the log keeps both.
        $getRecord = fn () => Http::get('http://127.0.0.1:'.self::PORT.'/xrpc/com.atproto.repo.getRecord', ['repo' => $thirdDid, 'collection' => 'app.bsky.feed.post', 'rkey' => substr($uri, strrpos($uri, '/') + 1)]);
        $getBlob = fn () => Http::get('http://127.0.0.1:'.self::PORT.'/xrpc/com.atproto.sync.getBlob', ['did' => $thirdDid, 'cid' => $blob['ref']['$link']]);
        $this->assertTrue($getRecord()->successful());
        $this->assertTrue($getBlob()->successful());

        Host::moderation()->record($uri)->because('Integration test')->takedown();
        Host::moderation()->blob($thirdDid, $blob['ref']['$link'])->takedown();
        $this->assertFalse($getRecord()->successful());
        $this->assertFalse($getBlob()->successful());

        Host::moderation()->record($uri)->restore();
        Host::moderation()->blob($thirdDid, $blob['ref']['$link'])->restore();
        $this->assertTrue($getRecord()->successful());
        $this->assertTrue($getBlob()->successful());
        $this->assertSame(['restore', 'restore', 'takedown', 'takedown'], Host::moderation()->history($thirdDid)->pluck('action')->all());

        // The firehose, read from the start: the changes above come back as events.
        $this->app['config']->set('atp-appview.hosting.events.source', 'firehose');
        Event::fake([RecordCreated::class, BlobReferenced::class, AccountDeactivated::class, AccountActivated::class]);
        $this->artisan('appview:host:listen', ['--from-start' => true, '--max-time' => 5])->assertSuccessful();

        Event::assertDispatched(RecordCreated::class, fn ($e) => $e->did === $thirdDid && $e->collection === 'app.bsky.feed.post' && $e->record['text'] === 'Hello from atp-appview');
        Event::assertDispatched(BlobReferenced::class, fn ($e) => $e->did === $thirdDid && $e->cid === $blob['ref']['$link'] && $e->mimeType === 'image/png');
        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->did === $did && $e->status === 'takendown');
        Event::assertDispatched(AccountActivated::class, fn ($e) => $e->did === $did);
        $seq = $this->app->make(\SocialDept\AtpAppview\Hosting\Firehose\Cursor::class)->get();
        $this->assertGreaterThan(0, $seq);

        // Deleting an account also drops its events from the PDS's firehose history, so
        // the deletion is read from where the last run stopped.
        Host::delete($thirdDid);
        Host::delete($secondDid);
        Host::delete($did);
        $this->assertNull(Host::account($did));

        Event::fake([RecordCreated::class, AccountDeactivated::class]);
        $this->artisan('appview:host:listen', ['--max-time' => 5])->expectsOutputToContain("from seq {$seq}")->assertSuccessful();

        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->did === $did && $e->status === 'deleted');
        Event::assertNotDispatched(RecordCreated::class);
        $this->assertSame('deleted', \SocialDept\AtpAppview\Hosting\Models\HostedAccount::query()->where('did', $did)->value('status'));

        $this->artisan('appview:host:stop')->assertSuccessful();
        $this->assertFalse($this->app->make(DockerRunner::class)->isRunning());
    }

    private function createAccount(string $handle, ?string $code): \Illuminate\Http\Client\Response
    {
        return Http::asJson()->post('http://127.0.0.1:'.self::PORT.'/xrpc/com.atproto.server.createAccount', $this->signUpBody($handle, $code));
    }

    /**
     * @return array<string, string>
     */
    private function signUpBody(string $handle, ?string $code): array
    {
        return array_filter([
            'handle' => $handle,
            'email' => str_replace('.', '-', $handle).'@example.com',
            'password' => 'integration-test-password',
            'inviteCode' => $code,
        ]);
    }

    private function waitForThePds(): void
    {
        $deadline = time() + 90;

        while (time() < $deadline) {
            try {
                if (Http::timeout(2)->get('http://127.0.0.1:'.self::PORT.'/xrpc/_health')->successful()) {
                    return;
                }
            } catch (\Throwable) {
                // Not listening yet.
            }

            usleep(500_000);
        }

        exec('docker logs --tail 30 '.escapeshellarg($this->container).' 2>&1', $logs);
        $this->fail("The PDS did not answer within 90 seconds:\n".implode("\n", $logs));
    }
}
