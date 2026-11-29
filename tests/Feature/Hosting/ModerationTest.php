<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Events\ModerationActionTaken;
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Local\LocalDriver;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\ModerationEvent;
use SocialDept\AtpAppview\Hosting\Moderation\Rules\ActOnLabels;
use SocialDept\AtpAppview\Hosting\Moderation\Rules\CountRecordLabels;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\TakeDownBadWords;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\User;

class ModerationTest extends HostingTestCase
{
    private const MOD = 'did:plc:moderation';

    private FakeDriver $pds;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('atp-appview.hosting.moderation.rules', [ActOnLabels::class, CountRecordLabels::class, TakeDownBadWords::class]);
    }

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
        HostedAccount::create(['did' => 'did:plc:alice', 'handle' => 'alice.example.test']);
    }

    private function label(string $uri, string $val, array $extra = []): array
    {
        return $extra + ['src' => self::MOD, 'uri' => $uri, 'val' => $val, 'cts' => now()->toIso8601ZuluString()];
    }

    public function test_an_account_takedown_is_logged_with_who_did_it_and_why(): void
    {
        Event::fake([ModerationActionTaken::class, AccountDeactivated::class]);
        $moderator = User::create(['name' => 'Mod']);

        $event = Host::moderation()->account('did:plc:alice')->by($moderator)->because('Spam reports')->takedown();

        $this->assertSame([['account', 'did:plc:alice', true]], $this->pds->subjects);
        $this->assertSame('takedown', $event->action);
        $this->assertSame('Spam reports', $event->reason);
        $this->assertSame([$moderator->getMorphClass(), (string) $moderator->id], [$event->causer_type, $event->causer_id]);
        Event::assertDispatched(ModerationActionTaken::class, fn ($e) => $e->event->is($event));
        Event::assertDispatched(AccountDeactivated::class, fn ($e) => $e->status === 'takendown');
    }

    public function test_a_record_takedown_names_the_exact_version(): void
    {
        Http::fake(['127.0.0.1:2583/xrpc/com.atproto.repo.getRecord*' => Http::response(['uri' => 'x', 'cid' => 'bafycurrent', 'value' => []])]);

        Host::moderation()->record('at://did:plc:alice/app.bsky.feed.post/3k')->takedown();
        Host::moderation()->record('at://did:plc:alice/app.bsky.feed.post/3j', 'bafygiven')->restore();
        Host::moderation()->blob('did:plc:alice', 'bafkimage')->takedown();

        $this->assertSame([
            ['record', 'at://did:plc:alice/app.bsky.feed.post/3k#bafycurrent', true],
            ['record', 'at://did:plc:alice/app.bsky.feed.post/3j#bafygiven', false],
            ['blob', 'did:plc:alice/bafkimage', true],
        ], $this->pds->subjects);
        $this->assertCount(3, Host::moderation()->history('did:plc:alice'));
    }

    public function test_tags_notes_and_the_rules_for_deleting(): void
    {
        $account = Host::moderation()->account('did:plc:alice');
        $account->tag('watch');
        $account->tag('review');
        $account->untag('watch');
        $account->note('Asked them about the links.');

        $this->assertSame(['review'], $account->tags());
        $this->assertSame([], $this->pds->subjects);
        $this->assertSame(['note', 'untag', 'tag', 'tag'], $account->history()->pluck('action')->all());

        $this->expectException(HostException::class);
        Host::moderation()->record('at://did:plc:alice/app.bsky.feed.post/3k', 'bafy')->delete();
    }

    public function test_the_local_driver_sends_record_and_blob_subjects(): void
    {
        Http::fake(['*' => Http::response([])]);
        $driver = $this->app->make(\SocialDept\AtpAppview\Hosting\HostManager::class)->driver('local');
        $this->assertInstanceOf(LocalDriver::class, $driver);

        $driver->takedownRecord('at://did:plc:alice/app.bsky.feed.post/3k', 'bafy', 'case-9');
        $driver->restoreBlob('did:plc:alice', 'bafk');

        Http::assertSentInOrder([
            fn (Request $r) => $r['subject'] === ['$type' => 'com.atproto.repo.strongRef', 'uri' => 'at://did:plc:alice/app.bsky.feed.post/3k', 'cid' => 'bafy']
                && $r['takedown'] === ['applied' => true, 'ref' => 'case-9'],
            fn (Request $r) => $r['subject'] === ['$type' => 'com.atproto.admin.defs#repoBlobRef', 'did' => 'did:plc:alice', 'cid' => 'bafk']
                && $r['takedown'] === ['applied' => false],
        ]);
    }

    public function test_an_account_label_from_a_trusted_labeler_takes_the_account_down(): void
    {
        $this->app['config']->set('atp-appview.hosting.moderation.labels', [
            ['on' => 'account', 'values' => ['!takedown'], 'labelers' => [self::MOD], 'action' => 'takedown'],
            ['on' => 'account', 'values' => ['spam'], 'action' => 'tag:review'],
        ]);

        Host::labels()->apply('did:plc:elsewhere', [$this->label('did:plc:alice', '!takedown', ['src' => 'did:plc:elsewhere'])]);
        $this->assertSame([], $this->pds->subjects);

        Host::labels()->apply(self::MOD, [$this->label('did:plc:alice', '!takedown'), $this->label('did:plc:alice', 'spam')]);

        $this->assertSame([['account', 'did:plc:alice', true]], $this->pds->subjects);
        $event = ModerationEvent::query()->where('action', 'takedown')->sole();
        $this->assertTrue($event->byRule(ActOnLabels::class));
        $this->assertSame('Labeled !takedown by '.self::MOD, $event->reason);
        $this->assertSame(['review'], Host::moderation()->account('did:plc:alice')->tags());
    }

    public function test_a_record_label_takes_the_record_down(): void
    {
        $this->app['config']->set('atp-appview.hosting.moderation.labels', [['on' => 'record', 'values' => ['!takedown'], 'action' => 'takedown']]);

        Host::labels()->apply(self::MOD, [$this->label('at://did:plc:alice/app.bsky.feed.post/3k', '!takedown', ['cid' => 'bafylabeled'])]);

        $this->assertSame([['record', 'at://did:plc:alice/app.bsky.feed.post/3k#bafylabeled', true]], $this->pds->subjects);
    }

    public function test_enough_labeled_records_tag_the_account_once_and_more_take_it_down(): void
    {
        $this->app['config']->set('atp-appview.hosting.moderation.record_counts', [
            ['values' => ['spam', 'scam'], 'count' => 3, 'within' => 1440, 'action' => 'tag:review'],
            ['values' => ['spam', 'scam'], 'count' => 5, 'within' => 1440, 'action' => 'takedown'],
        ]);
        $post = fn (int $n, string $val = 'spam') => $this->label("at://did:plc:alice/app.bsky.feed.post/{$n}", $val);
        $labels = Host::labels();

        $labels->apply(self::MOD, [$post(1), $post(2, 'scam')]);
        $this->assertSame([], Host::moderation()->account('did:plc:alice')->tags());

        $labels->apply(self::MOD, [$post(3)]);
        $labels->apply(self::MOD, [$post(4)]);
        $this->assertSame(['review'], Host::moderation()->account('did:plc:alice')->tags());
        $this->assertSame(1, ModerationEvent::query()->where('action', 'tag')->count());
        $this->assertSame('3 records labeled spam or scam within 1 day', ModerationEvent::query()->where('action', 'tag')->value('reason'));
        $this->assertSame([], $this->pds->subjects);

        $labels->apply(self::MOD, [$post(5)]);
        $this->assertSame([['account', 'did:plc:alice', true]], $this->pds->subjects);
    }

    public function test_an_applications_own_rule_runs_on_the_events_it_names(): void
    {
        Event::dispatch(new RecordCreated('did:plc:alice', 'app.bsky.feed.post', '3k', 'bafypost', ['text' => 'click this scam link'], '3rev', null));
        Event::dispatch(new RecordCreated('did:plc:alice', 'app.bsky.feed.post', '3j', 'bafyfine', ['text' => 'hello'], '3rev', null));

        $this->assertSame([['record', 'at://did:plc:alice/app.bsky.feed.post/3k#bafypost', true]], $this->pds->subjects);
        $this->assertTrue(ModerationEvent::sole()->byRule(TakeDownBadWords::class));
    }
}
