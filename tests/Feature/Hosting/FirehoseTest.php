<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Changes;
use SocialDept\AtpAppview\Hosting\Events\AccountActivated;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Events\BlobReferenced;
use SocialDept\AtpAppview\Hosting\Events\HandleChanged;
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Events\RecordDeleted;
use SocialDept\AtpAppview\Hosting\Firehose\Cursor;
use SocialDept\AtpAppview\Hosting\Firehose\RepoStream;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\User;
use SocialDept\AtpCbor\Core\CBOR;
use SocialDept\AtpCbor\Core\CID;

class FirehoseTest extends HostingTestCase
{
    private static function varint(int $n): string
    {
        $out = '';

        do {
            $byte = $n & 0x7F;
            $n >>= 7;
            $out .= chr($n > 0 ? $byte | 0x80 : $byte);
        } while ($n > 0);

        return $out;
    }

    /**
     * A CAR holding one block, and the block's CID.
     *
     * @return array{0: string, 1: string}
     */
    private static function car(array $record): array
    {
        $data = CBOR::encode($record);
        $cid = CID::forDagCborBytes($data);
        $header = CBOR::encode(['version' => 1, 'roots' => []]);
        $block = $cid->toBinary().$data;

        return [self::varint(strlen($header)).$header.self::varint(strlen($block)).$block, $cid->toString()];
    }

    private static function frame(string $type, array $body): string
    {
        return CBOR::encode(['op' => 1, 't' => $type]).CBOR::encode($body);
    }

    public function test_the_stream_decodes_commits_identities_and_accounts(): void
    {
        $post = ['$type' => 'app.bsky.feed.post', 'text' => 'hello', 'createdAt' => '2026-11-28T10:00:00Z'];
        [$car, $cid] = self::car($post);
        $stream = new RepoStream('http://127.0.0.1:2583');
        $batches = [];
        $stream->onBatch(function (array $items, ?int $seq) use (&$batches) {
            $batches[] = [$items, $seq];
        });

        $stream->receive(self::frame('#commit', [
            'seq' => 7, 'repo' => 'did:plc:alice', 'rev' => '3abc', 'time' => '2026-11-28T10:00:00Z', 'blocks' => $car,
            'ops' => [
                ['action' => 'create', 'path' => 'app.bsky.feed.post/3kpost', 'cid' => $cid],
                ['action' => 'delete', 'path' => 'app.bsky.feed.like/3klike', 'cid' => null],
            ],
        ]));
        $stream->receive(self::frame('#identity', ['seq' => 8, 'did' => 'did:plc:alice', 'handle' => 'alice.example.test']));
        $stream->receive(self::frame('#account', ['seq' => 9, 'did' => 'did:plc:alice', 'active' => false, 'status' => 'takendown']));
        $stream->receive(self::frame('#unknown', ['seq' => 10]));
        $stream->flush();

        [$items, $seq] = $batches[0];
        $this->assertSame(9, $seq);
        $this->assertCount(3, $items);

        $this->assertSame('commit', $items[0]['type']);
        $this->assertSame(7, $items[0]['seq']);
        // DAG-CBOR sorts keys, so the record comes back in another order.
        $this->assertEquals(['action' => 'create', 'collection' => 'app.bsky.feed.post', 'rkey' => '3kpost', 'cid' => $cid, 'record' => $post], $items[0]['ops'][0]);
        $this->assertNull($items[0]['ops'][1]['record']);

        $this->assertSame(['type' => 'identity', 'did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'seq' => 8, 'time' => null], $items[1]);
        $this->assertSame(['type' => 'account', 'did' => 'did:plc:alice', 'active' => false, 'status' => 'takendown', 'seq' => 9, 'time' => null], $items[2]);
    }

    public function test_an_error_frame_is_reported(): void
    {
        $stream = new RepoStream('http://127.0.0.1:2583');
        $errors = [];
        $stream->onError(function ($e) use (&$errors) {
            $errors[] = $e->getMessage();
        });

        $stream->receive(CBOR::encode(['op' => -1]).CBOR::encode(['error' => 'FutureCursor', 'message' => 'Cursor in the future.']));

        $this->assertSame(['PDS firehose error FutureCursor: Cursor in the future.'], $errors);
        $this->assertSame('ws://127.0.0.1:2583/xrpc/com.atproto.sync.subscribeRepos?cursor=42', $stream->url(42));
        $this->assertSame('ws://127.0.0.1:2583/xrpc/com.atproto.sync.subscribeRepos?cursor=0', $stream->url(0));
        $this->assertSame('ws://127.0.0.1:2583/xrpc/com.atproto.sync.subscribeRepos', $stream->url(null));
    }

    public function test_items_become_events(): void
    {
        Event::fake([RecordCreated::class, RecordDeleted::class, BlobReferenced::class]);
        $avatar = ['$type' => 'blob', 'ref' => ['$link' => 'bafkreiavatar'], 'mimeType' => 'image/png', 'size' => 1234];

        $this->app->make(Changes::class)->handle([[
            'type' => 'commit', 'did' => 'did:plc:alice', 'rev' => '3abc', 'seq' => 7,
            'ops' => [
                ['action' => 'create', 'collection' => 'app.bsky.actor.profile', 'rkey' => 'self', 'cid' => 'bafyprofile', 'record' => ['avatar' => $avatar, 'embed' => ['images' => [['image' => $avatar]]]]],
                ['action' => 'delete', 'collection' => 'app.bsky.feed.like', 'rkey' => '3klike', 'cid' => null, 'record' => null],
            ],
        ]]);

        Event::assertDispatched(RecordCreated::class, fn ($e) => $e->uri() === 'at://did:plc:alice/app.bsky.actor.profile/self' && $e->cid === 'bafyprofile' && $e->seq === 7);
        Event::assertDispatched(RecordDeleted::class, fn ($e) => $e->rkey === '3klike' && $e->record === null);
        Event::assertDispatchedTimes(BlobReferenced::class, 2);
        Event::assertDispatched(BlobReferenced::class, fn ($e) => $e->cid === 'bafkreiavatar' && $e->mimeType === 'image/png' && $e->size === 1234 && $e->uri === 'at://did:plc:alice/app.bsky.actor.profile/self');
    }

    public function test_identities_and_statuses_keep_the_accounts_table_current(): void
    {
        Event::fake([HandleChanged::class, AccountActivated::class, AccountDeactivated::class]);
        $events = $this->app->make(Changes::class);

        $events->handle([['type' => 'identity', 'did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'seq' => 1]]);
        Event::assertNotDispatched(HandleChanged::class);
        $this->assertSame('alice.example.test', HostedAccount::sole()->handle);

        $events->handle([
            ['type' => 'identity', 'did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'seq' => 2],
            ['type' => 'identity', 'did' => 'did:plc:alice', 'handle' => 'ally.example.test', 'seq' => 3],
            ['type' => 'account', 'did' => 'did:plc:alice', 'active' => false, 'status' => 'takendown', 'seq' => 4],
        ]);

        Event::assertDispatchedTimes(HandleChanged::class, 1);
        Event::assertDispatched(HandleChanged::class, fn ($e) => $e->previous === 'alice.example.test' && $e->handle === 'ally.example.test');
        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->status === 'takendown');
        $account = HostedAccount::sole();
        $this->assertSame('ally.example.test', $account->handle);
        $this->assertFalse($account->active);
        $this->assertSame('takendown', $account->status);

        $events->handle([['type' => 'account', 'did' => 'did:plc:alice', 'active' => true, 'status' => null, 'seq' => 5]]);
        Event::assertDispatched(AccountActivated::class);
        $this->assertNull(HostedAccount::sole()->status);
    }

    public function test_an_account_the_firehose_saw_first_can_still_be_claimed(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        $pds = new FakeDriver();
        Host::extend('fake', fn () => $pds);
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');

        $alice = User::create(['name' => 'Alice']);
        $invite = Host::signUp()->for($alice)->invite();
        $pds->signUpWith($invite->code, 'did:plc:alice', 'alice.example.test');
        $this->app->make(Changes::class)->handle([['type' => 'identity', 'did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'seq' => 1]]);

        $account = Host::claim('did:plc:alice');

        $this->assertTrue($account->user->is($alice));
        $this->assertSame(1, HostedAccount::count());
    }

    public function test_the_cursor_is_kept(): void
    {
        $cursor = $this->app->make(Cursor::class);

        $this->assertNull($cursor->get());
        $cursor->set(41);
        $cursor->set(42);
        $this->assertSame(42, $cursor->get());
        $cursor->forget();
        $this->assertNull($cursor->get());
    }

    public function test_sync_brings_the_table_in_step_with_the_pds(): void
    {
        $pds = new FakeDriver();
        Host::extend('fake', fn () => $pds);
        $this->app['config']->set('atp-appview.hosting.driver', 'fake');
        $pds->signUpWith('', 'did:plc:alice', 'alice.example.test');
        $pds->signUpWith('', 'did:plc:bob', 'bob.example.test');
        HostedAccount::create(['did' => 'did:plc:bob', 'handle' => 'old.example.test']);
        HostedAccount::create(['did' => 'did:plc:gone', 'handle' => 'gone.example.test']);

        $this->artisan('appview:host:sync')->expectsOutputToContain('Added 1 accounts, updated 1, marked 1 deleted.')->assertSuccessful();

        $this->assertSame('bob.example.test', HostedAccount::query()->where('did', 'did:plc:bob')->value('handle'));
        $this->assertSame('deleted', HostedAccount::query()->where('did', 'did:plc:gone')->value('status'));
        $this->artisan('appview:host:sync')->expectsOutputToContain('Added 0 accounts, updated 0, marked 0 deleted.');
    }
}
