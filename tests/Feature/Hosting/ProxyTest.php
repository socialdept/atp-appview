<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\User;

class ProxyTest extends HostingTestCase
{
    private const PDS = 'http://127.0.0.1:2583/';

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

    private function createAccount(array $body)
    {
        return $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.server.createAccount', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT_ENCODING' => 'gzip',
            'REMOTE_ADDR' => '203.0.113.7',
        ], json_encode($body));
    }

    public function test_it_forwards_the_request_and_returns_what_the_pds_answered(): void
    {
        Http::fake([self::PDS.'*' => Http::response('{"ok":true}', 201, ['Content-Type' => 'application/json', 'Set-Cookie' => 'device=1; Path=/account; HttpOnly', 'Transfer-Encoding' => 'chunked'])]);

        // Built by hand: a test request rebuilds its query string and drops the repeated parameter.
        $request = \Illuminate\Http\Request::create('/atp-appview/pds/xrpc/com.example.doThing', 'POST', [], ['session' => 'abc'], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer token',
            'HTTP_X_FORWARDED_FOR' => '6.6.6.6',
            'REMOTE_ADDR' => '203.0.113.7',
        ], '{"x":1}');
        $request->server->set('QUERY_STRING', 'a=1&a=2');
        $response = $this->createTestResponse($this->app->handle($request), $request);

        $response->assertStatus(201)->assertContent('{"ok":true}')->assertCookie('device', '1', false)->assertHeaderMissing('Transfer-Encoding');

        Http::assertSent(fn (Request $request) => $request->url() === self::PDS.'xrpc/com.example.doThing?a=1&a=2'
            && $request->method() === 'POST'
            && $request->body() === '{"x":1}'
            && $request->header('Authorization') === ['Bearer token']
            && $request->header('Host') === ['pds.example.test']
            && $request->header('X-Forwarded-For') === ['203.0.113.7']
            && $request->header('Accept-Encoding') === ['identity']
            && $request->header('Content-Type') === ['application/json']);
    }

    public function test_an_unreachable_pds_is_a_bad_gateway(): void
    {
        Http::fake(fn () => throw new ConnectionException('refused'));

        $this->getJson('/atp-appview/pds/xrpc/com.example.doThing')->assertStatus(502)->assertJson(['error' => 'UpstreamFailure']);
    }

    public function test_a_browser_preflight_skips_the_hooks_and_gets_the_pdss_answer(): void
    {
        Http::fake([self::PDS.'*' => Http::response('', 204, ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'POST'])]);

        $this->call('OPTIONS', '/atp-appview/pds/xrpc/com.atproto.server.createAccount', [], [], [], [
            'HTTP_ORIGIN' => 'https://app.example.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', '*');

        Http::assertSent(fn (Request $request) => $request->method() === 'OPTIONS');
    }

    public function test_a_refusal_from_a_hook_can_be_read_by_a_browser(): void
    {
        Http::fake();

        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.server.createAccount', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'https://app.example.test',
        ], json_encode(['handle' => 'alice.example.test']))
            ->assertStatus(400)
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJson(['error' => 'InvalidInviteCode']);
    }

    public function test_managed_sign_ups_need_a_code_the_application_issued(): void
    {
        Http::fake();

        $this->createAccount(['handle' => 'alice.example.test'])
            ->assertStatus(400)
            ->assertJson(['error' => 'InvalidInviteCode', 'message' => 'Sign-ups need an invite code.']);

        $this->createAccount(['handle' => 'alice.example.test', 'inviteCode' => 'made-on-the-pds'])
            ->assertStatus(400)
            ->assertJson(['message' => 'The invite code does not exist.']);

        Http::assertNothingSent();
    }

    public function test_an_expired_code_is_refused_before_the_pds_sees_it(): void
    {
        Http::fake();
        $invite = Host::signUp()->expiresIn(5)->invite();
        $this->travel(10)->minutes();

        $this->createAccount(['handle' => 'alice.example.test', 'inviteCode' => $invite->code])
            ->assertStatus(400)
            ->assertJson(['message' => 'The invite code has expired.']);

        Http::assertNothingSent();
    }

    public function test_a_sign_up_with_a_good_code_is_claimed_for_its_user(): void
    {
        $alice = User::create(['name' => 'Alice']);
        $invite = Host::signUp()->for($alice)->invite();
        $this->pds->signUpWith($invite->code, 'did:plc:alice', 'alice.example.test');
        Http::fake([self::PDS.'xrpc/com.atproto.server.createAccount' => Http::response(['did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'accessJwt' => 'a', 'refreshJwt' => 'r'])]);

        $this->createAccount(['handle' => 'alice.example.test', 'inviteCode' => $invite->code])->assertOk()->assertJson(['did' => 'did:plc:alice']);

        $this->assertTrue(HostedAccount::sole()->user->is($alice));
    }

    public function test_closed_refuses_every_sign_up_and_open_lets_them_through(): void
    {
        Http::fake([self::PDS.'*' => Http::response(['did' => 'did:plc:bob', 'handle' => 'bob.example.test'])]);

        $this->app['config']->set('atp-appview.hosting.sign_up.mode', 'closed');
        $this->createAccount(['handle' => 'bob.example.test', 'inviteCode' => 'x'])->assertStatus(400)->assertJson(['message' => 'Sign-ups are closed.']);
        Http::assertNothingSent();

        $this->app['config']->set('atp-appview.hosting.sign_up.mode', 'open');
        $this->pds->signUpWith('', 'did:plc:bob', 'bob.example.test');
        $this->createAccount(['handle' => 'bob.example.test'])->assertOk();
        $this->assertSame('did:plc:bob', HostedAccount::sole()->did);
    }

    private function signUpApi(array $body)
    {
        return $this->call('POST', '/atp-appview/pds/@atproto/oauth-provider/~api/sign-up', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body + ['locale' => 'en', 'password' => 'x']));
    }

    public function test_the_pds_sign_up_pages_get_the_same_checks_in_oauths_shape(): void
    {
        Http::fake();
        $this->app['config']->set('atp-appview.hosting.proxy.reserved_handles', ['example']);

        $this->signUpApi(['handle' => 'alice.example.test', 'email' => 'a@example.com'])
            ->assertStatus(400)
            ->assertExactJson(['error' => 'invalid_request', 'error_description' => 'Sign-ups need an invite code.']);

        $this->signUpApi(['handle' => 'example.example.test', 'email' => 'a@example.com', 'inviteCode' => 'x'])
            ->assertStatus(400)
            ->assertExactJson(['error' => 'handle_unavailable', 'error_description' => 'Reserved handle', 'reason' => 'taken']);

        $this->call('POST', '/atp-appview/pds/@atproto/oauth-provider/~api/verify-handle-availability', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"handle":"example.example.test"}')
            ->assertStatus(400)
            ->assertJson(['error' => 'handle_unavailable']);

        $this->signUpApi(['handle' => 'alice.example.test', 'email' => 'a@mailinator.com'])
            ->assertStatus(400)
            ->assertJson(['error' => 'invalid_request', 'error_description' => 'This email address is not supported, please use a different email.']);

        Http::assertNothingSent();
    }

    public function test_a_sign_up_through_the_pds_pages_is_claimed_for_its_user(): void
    {
        $alice = User::create(['name' => 'Alice']);
        $invite = Host::signUp()->for($alice)->invite();
        $this->pds->signUpWith($invite->code, 'did:plc:alice', 'alice.example.test');
        Http::fake([self::PDS.'@atproto/oauth-provider/~api/sign-up' => Http::response(['account' => ['did' => 'did:plc:alice', 'pds' => 'did:web:pds.example.test', 'handle' => 'alice.example.test', 'deactivated' => false]])]);

        $this->signUpApi(['handle' => 'alice.example.test', 'email' => 'a@example.com', 'inviteCode' => $invite->code])->assertOk();

        $this->assertTrue(HostedAccount::sole()->user->is($alice));
    }

    public function test_an_oauth_sign_up_page_with_an_invite_gets_the_prefill_script(): void
    {
        Http::fake([self::PDS.'oauth/authorize*' => Http::response('<html><head></head><body></body></html>', 200, ['Content-Type' => 'text/html'])]);

        $this->get('/atp-appview/pds/oauth/authorize?client_id=x&request_uri=y&invite=code-1')->assertSee('signup-invite.js', false);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth/authorize?client_id=x&request_uri=y&invite=code-1'));
    }

    public function test_the_apps_own_oauth_sign_ups_get_an_invite_filled_in(): void
    {
        $this->app['config']->set('atp-appview.hosting.sign_up.oauth_clients', ['https://example.app/client-metadata.json']);
        Http::fake([
            self::PDS.'oauth/par' => Http::response(['request_uri' => 'urn:ietf:params:oauth:request_uri:req-1', 'expires_in' => 299], 201),
            self::PDS.'oauth/authorize*' => Http::response('<html><head></head><body></body></html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $par = fn (array $form) => $this->call('POST', '/atp-appview/pds/oauth/par', $form, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($form));

        $par(['client_id' => 'https://example.app/client-metadata.json', 'prompt' => 'create', 'response_type' => 'code'])->assertStatus(201);

        $invite = \SocialDept\AtpAppview\Hosting\Models\Invite::sole();
        $this->get('/atp-appview/pds/oauth/authorize?client_id=x&request_uri='.rawurlencode('urn:ietf:params:oauth:request_uri:req-1'))
            ->assertSee('data-invite="'.$invite->code.'"', false);

        // Another client, or a plain sign-in, gets none.
        $par(['client_id' => 'https://elsewhere.test/client-metadata.json', 'prompt' => 'create']);
        $par(['client_id' => 'https://example.app/client-metadata.json']);
        $this->assertSame(1, \SocialDept\AtpAppview\Hosting\Models\Invite::count());
    }

    public function test_oauth_sign_up_invites_only_run_in_managed_mode(): void
    {
        $this->app['config']->set('atp-appview.hosting.sign_up.mode', 'invite-only');

        $this->assertNotContains('oauth/par', $this->app->make(\SocialDept\AtpAppview\Hosting\Proxy\Hooks::class)->methods());
    }

    public function test_reserved_handles_are_refused(): void
    {
        Http::fake();
        $this->app['config']->set('atp-appview.hosting.sign_up.mode', 'open');
        $this->app['config']->set('atp-appview.hosting.proxy.reserved_handles', ['example', 'support']);

        $this->createAccount(['handle' => 'Example.example.test'])
            ->assertStatus(400)
            ->assertJson(['error' => 'HandleNotAvailable', 'message' => 'Reserved handle']);

        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.identity.updateHandle', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"handle":"support.example.test"}')
            ->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_handles_elsewhere_and_unreserved_names_pass(): void
    {
        Http::fake([self::PDS.'*' => Http::response([])]);
        $this->app['config']->set('atp-appview.hosting.proxy.reserved_handles', ['admin']);

        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.identity.updateHandle', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"handle":"admin.other.test"}')->assertOk();
        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.identity.updateHandle', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"handle":"alice.example.test"}')->assertOk();
    }

    public function test_disposable_email_addresses_are_refused_at_sign_up_and_on_change(): void
    {
        Http::fake([self::PDS.'*' => Http::response([])]);
        $this->app['config']->set('atp-appview.hosting.sign_up.mode', 'open');

        $this->createAccount(['handle' => 'alice.example.test', 'email' => 'alice@Mailinator.com'])
            ->assertStatus(400)
            ->assertJson(['error' => 'InvalidRequest', 'message' => 'This email address is not supported, please use a different email.']);
        $this->createAccount(['handle' => 'alice.example.test', 'email' => 'alice@inbox.mailinator.com'])->assertStatus(400);
        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.server.updateEmail', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"email":"a@yopmail.com"}')
            ->assertStatus(400);

        Http::assertNothingSent();

        $this->call('POST', '/atp-appview/pds/xrpc/com.atproto.server.updateEmail', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"email":"a@example.com"}')
            ->assertOk();
    }

    public function test_the_application_can_add_and_allow_email_domains(): void
    {
        $this->app['config']->set('atp-appview.hosting.proxy.disposable_email.block', ['throwaway.test']);
        $this->app['config']->set('atp-appview.hosting.proxy.disposable_email.allow', ['mailinator.com']);
        $domains = $this->app->make(\SocialDept\AtpAppview\Hosting\Support\DisposableEmailDomains::class);

        $this->assertTrue($domains->matches('a@throwaway.test'));
        $this->assertFalse($domains->matches('a@mailinator.com'));
        $this->assertTrue($domains->matches('a@yopmail.com'));
        $this->assertFalse($domains->matches('not-an-address'));
    }

    public function test_the_sign_up_page_gets_the_prefill_script_only_with_an_invite(): void
    {
        $page = '<html><head><title>Sign up</title></head><body></body></html>';
        Http::fake([self::PDS.'account/sign-up*' => Http::response($page, 200, ['Content-Type' => 'text/html; charset=utf-8', 'ETag' => '"abc"'])]);

        $this->get('/atp-appview/pds/account/sign-up?invite=code-1')
            ->assertOk()
            ->assertSee('<script src="/@atp-appview/signup-invite.js" data-invite="code-1"></script></head>', false)
            ->assertHeaderMissing('ETag');

        $this->get('/atp-appview/pds/account/sign-up')->assertOk()->assertDontSee('signup-invite.js', false);
    }

    public function test_the_prefill_script_is_served(): void
    {
        $this->get('/atp-appview/pds/@atp-appview/signup-invite.js')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertSee('input[name="inviteCode"]', false)
            ->assertSee('dataset.invite', false);
    }

    public function test_nginx_routes_only_hooked_paths_through_the_app(): void
    {
        $this->assertSame(0, Artisan::call('appview:host:nginx', ['--app' => 'https://127.0.0.1', '--listen' => '127.0.0.1:443 ssl']));
        $nginx = Artisan::output();

        foreach ([
            'listen 127.0.0.1:443 ssl;',
            'server_name pds.example.test *.example.test;',
            'location = /@atproto/oauth-provider/~api/sign-up {',
            'location = /@atp-appview/signup-invite.js {',
            'rewrite ^ /atp-appview/pds$uri break;',
            'proxy_ssl_name 127.0.0.1;',
            'proxy_pass http://127.0.0.1:2583;',
            'proxy_set_header Connection $atp_host_connection;',
        ] as $line) {
            $this->assertStringContainsString($line, $nginx);
        }
    }

    public function test_caddy_routes_only_hooked_paths_through_the_app(): void
    {
        $this->app['config']->set('app.url', 'https://example.app');

        $this->assertSame(0, Artisan::call('appview:host:caddy'));
        $caddy = Artisan::output();

        foreach ([
            'pds.example.test, *.example.test {',
            '/xrpc/com.atproto.server.createAccount ',
            ' /@atproto/oauth-provider/~api/sign-up ',
            ' /@atproto/oauth-provider/~api/verify-handle-availability ',
            ' /account/sign-up ',
            ' /oauth/authorize ',
            ' /xrpc/com.atproto.repo.applyWrites ',
            ' /@atp-appview/signup-invite.js',
            'rewrite * /atp-appview/pds{uri}',
            'reverse_proxy https://example.app {',
            'header_up Host example.app',
            'reverse_proxy 127.0.0.1:2583',
        ] as $line) {
            $this->assertStringContainsString($line, $caddy);
        }

        // With events from the firehose, record writes go straight to the PDS.
        $this->app['config']->set('atp-appview.hosting.events.source', 'firehose');
        Artisan::call('appview:host:caddy');
        $this->assertStringNotContainsString('createRecord', Artisan::output());
    }
}
