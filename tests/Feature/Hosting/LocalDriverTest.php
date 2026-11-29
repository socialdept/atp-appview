<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Exceptions\PdsRequestFailed;
use SocialDept\AtpAppview\Hosting\Local\Secrets;

class LocalDriverTest extends HostingTestCase
{
    private const PDS = 'http://127.0.0.1:2583/xrpc/';

    public function test_it_issues_single_use_invites_as_the_admin(): void
    {
        Http::fake([self::PDS.'com.atproto.server.createInviteCode' => Http::response(['code' => 'pds-example-test-abcde'])]);

        $this->assertSame('pds-example-test-abcde', Host::issueInvite());

        $password = $this->app->make(Secrets::class)->adminPassword();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['useCount'] === 1
            && $request->header('Authorization')[0] === 'Basic '.base64_encode("admin:{$password}"));
    }

    public function test_disabling_no_codes_sends_nothing(): void
    {
        Http::fake();

        Host::disableInvites([]);

        Http::assertNothingSent();
    }

    public function test_it_lists_accounts_with_their_details(): void
    {
        Http::fake([
            self::PDS.'com.atproto.sync.listRepos*' => Http::response([
                'cursor' => 'did:plc:bbb',
                'repos' => [
                    ['did' => 'did:plc:aaa', 'head' => 'x', 'rev' => '1', 'active' => true],
                    ['did' => 'did:plc:bbb', 'head' => 'y', 'rev' => '2', 'active' => false, 'status' => 'takendown'],
                ],
            ]),
            self::PDS.'com.atproto.admin.getAccountInfos*' => Http::response(['infos' => [
                ['did' => 'did:plc:aaa', 'handle' => 'alice.example.test', 'email' => 'alice@example.test', 'emailConfirmedAt' => '2026-11-28T10:05:00.000Z', 'indexedAt' => '2026-11-28T10:00:00.000Z'],
                ['did' => 'did:plc:bbb', 'handle' => 'handle.invalid', 'indexedAt' => '2026-11-28T11:00:00.000Z'],
            ]]),
        ]);

        $page = Host::accounts(limit: 2);

        $this->assertCount(2, $page->accounts);
        $this->assertSame('alice.example.test', $page->accounts[0]->handle);
        $this->assertSame('alice@example.test', $page->accounts[0]->email);
        $this->assertSame('2026-11-28T10:05:00+00:00', $page->accounts[0]->emailConfirmedAt?->toIso8601String());
        $this->assertNull($page->accounts[1]->emailConfirmedAt);
        $this->assertTrue($page->accounts[0]->active);
        $this->assertNull($page->accounts[1]->handle);
        $this->assertTrue($page->accounts[1]->isTakenDown());
        $this->assertSame('did:plc:bbb', $page->cursor);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'getAccountInfos?dids=did%3Aplc%3Aaaa&dids=did%3Aplc%3Abbb'));
    }

    public function test_a_short_page_is_the_last(): void
    {
        Http::fake([
            self::PDS.'com.atproto.sync.listRepos*' => Http::response(['cursor' => 'did:plc:aaa', 'repos' => [['did' => 'did:plc:aaa', 'active' => true]]]),
            self::PDS.'com.atproto.admin.getAccountInfos*' => Http::response(['infos' => []]),
        ]);

        $this->assertFalse(Host::accounts(limit: 100)->hasMore());
    }

    public function test_an_unknown_account_is_null(): void
    {
        Http::fake([self::PDS.'com.atproto.admin.getAccountInfo*' => Http::response(['error' => 'AccountNotFound', 'message' => 'Account not found'], 400)]);

        $this->assertNull(Host::account('did:plc:nobody'));
    }

    public function test_other_failures_are_thrown(): void
    {
        Http::fake([self::PDS.'*' => Http::response(['error' => 'AuthRequired', 'message' => 'Unauthorized'], 401)]);

        $this->expectException(PdsRequestFailed::class);
        $this->expectExceptionMessage('com.atproto.admin.getAccountInfo failed with 401: Unauthorized');

        Host::account('did:plc:aaa');
    }

    public function test_takedown_and_restore_set_the_repo_status(): void
    {
        Http::fake([self::PDS.'com.atproto.admin.updateSubjectStatus' => Http::response([])]);

        Host::takedown('did:plc:aaa', 'case-12');
        Host::restore('did:plc:aaa');

        Http::assertSentInOrder([
            fn (Request $request) => $request['subject'] === ['$type' => 'com.atproto.admin.defs#repoRef', 'did' => 'did:plc:aaa']
                && $request['takedown'] === ['applied' => true, 'ref' => 'case-12'],
            fn (Request $request) => $request['takedown'] === ['applied' => false],
        ]);
    }
}
