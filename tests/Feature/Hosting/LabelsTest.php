<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Events\LabelApplied;
use SocialDept\AtpAppview\Hosting\Events\LabelRemoved;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Models\Label;
use SocialDept\AtpAppview\Hosting\Models\Labeler;
use SocialDept\AtpSupport\Data\DidDocument;
use SocialDept\AtpSupport\Resolver;

class LabelsTest extends HostingTestCase
{
    private const MOD = 'did:plc:moderation';

    private const OTHER = 'did:plc:otherlabeler';

    protected function setUp(): void
    {
        parent::setUp();

        HostedAccount::create(['did' => 'did:plc:alice', 'handle' => 'alice.example.test']);
        HostedAccount::create(['did' => 'did:plc:bob', 'handle' => 'bob.example.test']);
    }

    private function label(string $uri, string $val, array $extra = []): array
    {
        return $extra + ['ver' => 1, 'src' => self::MOD, 'uri' => $uri, 'val' => $val, 'cts' => '2026-11-28T10:00:00.000Z', 'sig' => 'x'];
    }

    private function resolves(string $did, ?string $endpoint): void
    {
        $this->mock(Resolver::class)->shouldReceive('resolveDid')->with($did, false)->andReturn(DidDocument::fromArray([
            'id' => $did,
            'service' => $endpoint ? [['id' => '#atproto_labeler', 'type' => 'AtprotoLabeler', 'serviceEndpoint' => $endpoint.'/']] : [],
        ]));
    }

    public function test_following_finds_the_labeler_from_its_did_document(): void
    {
        $this->resolves(self::MOD, 'https://mod.example.test');

        $labeler = Host::labels()->follow(self::MOD);

        $this->assertSame('https://mod.example.test', $labeler->endpoint);
        $this->assertSame([self::MOD], Host::labels()->labelers()->pluck('did')->all());
    }

    public function test_an_account_that_is_not_a_labeler_is_refused(): void
    {
        $this->resolves('did:plc:alice', null);

        $this->artisan('appview:host:labelers', ['action' => 'follow', 'did' => 'did:plc:alice'])
            ->expectsOutputToContain('is not a labeler')
            ->assertFailed();
    }

    public function test_only_labels_about_the_pds_accounts_and_records_are_kept(): void
    {
        Event::fake([LabelApplied::class]);

        $result = Host::labels()->apply(self::MOD, [
            $this->label('did:plc:alice', 'spam'),
            $this->label('at://did:plc:alice/app.bsky.feed.post/3kpost', 'scam', ['cid' => 'bafypost']),
            $this->label('did:plc:stranger', 'spam'),
            $this->label('at://did:plc:stranger/app.bsky.feed.post/3k', 'spam'),
            $this->label('did:plc:bob', 'spam', ['src' => self::OTHER]),
        ]);

        $this->assertSame(['applied' => 2, 'removed' => 0], $result);
        $this->assertSame(['did:plc:alice', 'at://did:plc:alice/app.bsky.feed.post/3kpost'], Label::query()->orderBy('id')->pluck('uri')->all());
        $this->assertSame('bafypost', Label::query()->where('val', 'scam')->value('cid'));
        Event::assertDispatched(LabelApplied::class, fn ($e) => $e->onAccount() && $e->label->val === 'spam');
        Event::assertDispatched(LabelApplied::class, fn ($e) => ! $e->onAccount() && $e->label->did === 'did:plc:alice');
    }

    public function test_negations_expiry_and_older_labels(): void
    {
        Event::fake([LabelApplied::class, LabelRemoved::class]);
        $labels = Host::labels();
        $labels->apply(self::MOD, [$this->label('did:plc:alice', 'spam')]);

        // The same label again only refreshes it.
        $labels->apply(self::MOD, [$this->label('did:plc:alice', 'spam', ['cts' => '2026-11-28T11:00:00.000Z'])]);
        Event::assertDispatchedTimes(LabelApplied::class, 1);

        // A negation older than the label does not take it off.
        $labels->apply(self::MOD, [$this->label('did:plc:alice', 'spam', ['neg' => true, 'cts' => '2026-11-28T09:00:00.000Z'])]);
        $this->assertSame(1, Label::count());

        $labels->apply(self::MOD, [$this->label('did:plc:alice', 'spam', ['neg' => true, 'cts' => '2026-11-28T12:00:00.000Z'])]);
        $this->assertSame(0, Label::count());
        Event::assertDispatched(LabelRemoved::class, fn ($e) => $e->label->val === 'spam');

        $labels->apply(self::MOD, [$this->label('did:plc:bob', 'spam', ['exp' => now()->subMinute()->toIso8601ZuluString()])]);
        $this->assertSame(0, Label::count());
    }

    public function test_counting_labels_on_records(): void
    {
        $this->freezeSecond();
        $labels = Host::labels();
        $labels->apply(self::MOD, [
            $this->label('did:plc:alice', 'spam'),
            $this->label('at://did:plc:alice/app.bsky.feed.post/1', 'spam', ['cts' => now()->subHours(2)->toIso8601ZuluString()]),
            $this->label('at://did:plc:alice/app.bsky.feed.post/2', 'scam', ['cts' => now()->subHours(3)->toIso8601ZuluString()]),
            $this->label('at://did:plc:alice/app.bsky.feed.post/3', 'spam', ['cts' => now()->subDays(3)->toIso8601ZuluString()]),
        ]);
        // The same record, labeled by a second labeler, counts once.
        $labels->apply(self::OTHER, [$this->label('at://did:plc:alice/app.bsky.feed.post/1', 'spam', ['src' => self::OTHER])]);

        $this->assertSame(3, $labels->count('did:plc:alice', ['spam', 'scam']));
        $this->assertSame(2, $labels->count('did:plc:alice', ['spam', 'scam'], since: now()->subDay()));
        $this->assertSame(1, $labels->count('did:plc:alice', ['spam'], on: 'account'));
        $this->assertSame(4, $labels->count('did:plc:alice', ['spam', 'scam'], on: 'all'));
        $this->assertCount(5, $labels->for('did:plc:alice'));
    }

    public function test_backfill_asks_about_accounts_alone_when_wildcards_are_refused(): void
    {
        Labeler::create(['did' => self::MOD, 'endpoint' => 'https://mod.example.test']);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '%2A')) {
                return Http::response(['error' => 'InvalidRequest', 'message' => 'Support for wildcard label queries is temporarily disabled'], 400);
            }

            return str_contains($request->url(), 'cursor=')
                ? Http::response(['labels' => []])
                : Http::response(['cursor' => 'next', 'labels' => [$this->label('did:plc:bob', '!hide')]]);
        });

        $this->artisan('appview:host:labels-backfill')->expectsOutputToContain('Stored 1 labels and removed 0.')->assertSuccessful();

        $this->assertFalse(Labeler::find(self::MOD)->wildcards);
        $this->assertSame('!hide', Label::sole()->val);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uriPatterns=did%3Aplc%3Aalice&uriPatterns=did%3Aplc%3Abob&sources=did%3Aplc%3Amoderation'));
    }

    public function test_unfollowing_forgets_the_labels(): void
    {
        Labeler::create(['did' => self::MOD, 'endpoint' => 'https://mod.example.test']);
        Host::labels()->apply(self::MOD, [$this->label('did:plc:alice', 'spam')]);

        $this->artisan('appview:host:labelers', ['action' => 'unfollow', 'did' => self::MOD])->assertSuccessful();

        $this->assertSame(0, Label::count());
        $this->artisan('appview:host:labelers')->expectsOutputToContain('No labelers are followed')->assertSuccessful();
    }
}
