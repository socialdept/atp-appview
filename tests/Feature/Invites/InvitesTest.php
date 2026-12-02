<?php

namespace SocialDept\AtpAppview\Tests\Feature\Invites;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use SocialDept\AtpAppview\AtpAppviewServiceProvider;
use SocialDept\AtpAppview\Facades\Invites;
use SocialDept\AtpAppview\Invites\Events\AccessGranted;
use SocialDept\AtpAppview\Invites\Events\AccountWaitlisted;
use SocialDept\AtpAppview\Invites\Events\InviteRedeemed;
use SocialDept\AtpAppview\Invites\Exceptions\InviteRefused;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Invites\Models\InviteUse;
use SocialDept\AtpAppview\Tests\TestCase;
use SocialDept\AtpClient\AtpClientServiceProvider;
use SocialDept\AtpClient\Auth\AuthorizationServerDiscovery;
use SocialDept\AtpClient\Auth\ServiceAuth;
use SocialDept\AtpClient\Data\AuthorizationServerMetadata;
use SocialDept\AtpClient\Data\ServiceAuthToken;
use SocialDept\AtpSupport\AtpSupportServiceProvider;
use SocialDept\AtpSupport\Data\DidDocument;
use SocialDept\AtpSupport\Facades\Resolver;

/**
 * The invite gate: accounts need access to start a session and to act as a
 * viewer, and get it with a code, from an operator, or automatically.
 */
class InvitesTest extends TestCase
{
    protected const ALICE = 'did:plc:alice';

    protected const AUDIENCE = 'did:web:app.example';

    protected const METHOD = 'com.example.createSession';

    protected function getPackageProviders($app): array
    {
        return [AtpSupportServiceProvider::class, AtpClientServiceProvider::class, AtpAppviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('app.name', 'Example');
        $app['config']->set('auth.providers.users.model', InviteTestUser::class);
        $app['config']->set('atp-client.service_auth.audience', self::AUDIENCE);
        $app['config']->set('atp-appview.auth.frontend.session_method', self::METHOD);
        $app['config']->set('atp-appview.auth.invites.gate', true);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->get('/login', fn () => 'login')->name('login');
        $router->middleware(['web', 'atp.admitted'])->get('/home', fn () => 'home');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate')->run();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('did')->unique();
            $table->string('handle')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Resolver::shouldReceive('resolveDid')->with(self::ALICE, false)->andReturn(DidDocument::fromArray([
            'id' => self::ALICE,
            'alsoKnownAs' => ['at://alice.test'],
            'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://pds.example']],
        ]));
        Resolver::shouldReceive('handleToDid')->with('alice.test')->andReturn(self::ALICE);

        $this->mock(AuthorizationServerDiscovery::class)->shouldReceive('discover')->with('https://pds.example')->andReturn(new AuthorizationServerMetadata(
            issuer: 'https://auth.example',
            authorizationEndpoint: 'https://auth.example/oauth/authorize',
            tokenEndpoint: 'https://auth.example/oauth/token',
            parEndpoint: 'https://auth.example/oauth/par',
            pdsEndpoint: 'https://pds.example',
            revocationEndpoint: 'https://auth.example/oauth/revoke',
        ));

        $this->mock(ServiceAuth::class, function ($mock) {
            $mock->shouldReceive('fromHeader')->andReturn('jwt');
            $mock->shouldReceive('verify')->with('jwt', self::AUDIENCE, self::METHOD)
                ->andReturn(new ServiceAuthToken(self::ALICE, self::AUDIENCE, self::METHOD, time() + 60));
        });
    }

    protected function startServerSession(array $body = [])
    {
        return $this->postJson(route('atp.session.store'), $body, ['Authorization' => 'Bearer jwt']);
    }

    public function test_an_account_without_access_is_turned_away_and_waits(): void
    {
        Event::fake([AccountWaitlisted::class]);

        $this->startServerSession()
            ->assertForbidden()
            ->assertExactJson(['error' => 'InviteRequired', 'message' => 'An invite is needed to sign in here.']);
        $this->startServerSession()->assertForbidden();

        $this->assertGuest('web');
        $this->assertSame(0, InviteTestUser::count());
        $this->assertSame(Access::WAITING, Invites::access(self::ALICE)->state);
        $this->assertSame(2, Invites::access(self::ALICE)->attempts);
        $this->assertSame('alice.test', Invites::access(self::ALICE)->handle);
        Event::assertDispatchedTimes(AccountWaitlisted::class, 1);
    }

    public function test_a_code_sent_with_the_session_lets_the_account_in(): void
    {
        Event::fake([InviteRedeemed::class, AccessGranted::class]);
        $invite = Invites::issue(uses: 2);

        $this->assertMatchesRegularExpression('/^example-[a-z0-9]{5}-[a-z0-9]{5}$/', $invite->code);

        $this->startServerSession(['invite' => $invite->code])->assertOk();

        $this->assertAuthenticated('web');
        $access = Invites::access(self::ALICE);
        $this->assertSame(Access::ADMITTED, $access->state);
        $this->assertSame(Access::VIA_INVITE, $access->via);
        $this->assertSame($invite->id, $access->invite_id);
        $this->assertSame(1, $invite->fresh()->uses);
        $this->assertSame(InviteUse::SIGN_IN, InviteUse::sole()->path);
        Event::assertDispatched(InviteRedeemed::class, fn ($e) => $e->did === self::ALICE);
        Event::assertDispatched(AccessGranted::class);

        // Let in, it signs in again without a code.
        $this->startServerSession()->assertOk();
    }

    public function test_a_code_that_cannot_be_used_is_refused_with_its_reason(): void
    {
        $used = Invites::issue();
        Invites::redeem($used->code, 'did:plc:bob');
        $expired = Invites::issue(expiresIn: 1);
        $this->travel(2)->minutes();
        $forBob = Invites::issue(for: 'did:plc:bob');
        $disabled = Invites::issue();
        $disabled->forceFill(['disabled_at' => now()])->save();

        foreach ([
            'nope-xxxxx-xxxxx' => 'The invite code does not exist.',
            $used->code => 'The invite code has already been used.',
            $expired->code => 'The invite code has expired.',
            $forBob->code => 'The invite code is for another account.',
            $disabled->code => 'The invite code is no longer valid.',
        ] as $code => $message) {
            $this->startServerSession(['invite' => $code])
                ->assertForbidden()
                ->assertExactJson(['error' => 'InvalidInviteCode', 'message' => $message]);
        }

        $this->assertGuest('web');
    }

    public function test_users_from_before_the_gate_are_let_in(): void
    {
        InviteTestUser::query()->create(['did' => self::ALICE, 'handle' => 'alice.test']);

        $this->startServerSession()->assertOk();

        $this->assertSame(Access::VIA_EXISTING, Invites::access(self::ALICE)->via);
    }

    public function test_an_operator_lets_accounts_in_from_the_waitlist(): void
    {
        foreach (['did:plc:first', 'did:plc:second', 'did:plc:third'] as $i => $did) {
            $this->travel(1)->minutes();
            Invites::turnedAway($did);
        }

        $this->artisan('appview:invites:admit', ['--waiting' => 2])
            ->expectsOutputToContain('Let in 2 accounts.')
            ->assertSuccessful();

        $this->assertTrue(Invites::admits('did:plc:first'));
        $this->assertTrue(Invites::admits('did:plc:second'));
        $this->assertFalse(Invites::admits('did:plc:third'));
        $this->assertSame(Access::VIA_WAITLIST, Invites::access('did:plc:first')->via);

        $this->artisan('appview:invites:admit', ['--waiting' => 1])
            ->expectsOutputToContain('Let in 1 account.')
            ->assertSuccessful();

        $this->assertTrue(Invites::admits('did:plc:third'));
    }

    public function test_a_revoked_account_is_turned_away_again_and_cannot_redeem(): void
    {
        $user = InviteTestUser::query()->create(['did' => self::ALICE, 'handle' => 'alice.test']);
        Invites::admit(self::ALICE);
        $this->actingAs($user)->get('/home')->assertOk();

        Invites::revoke(self::ALICE);

        $this->actingAs($user)->get('/home')->assertForbidden();
        $this->startServerSession(['invite' => Invites::issue()->code])
            ->assertForbidden()
            ->assertJson(['error' => 'InvalidInviteCode', 'message' => 'This account cannot sign in here.']);
        $this->expectException(InviteRefused::class);
        Invites::redeem(Invites::issue()->code, self::ALICE);
    }

    public function test_the_issue_command_makes_codes(): void
    {
        $this->artisan('appview:invites:issue', ['--count' => 2, '--uses' => 5])->assertSuccessful();

        $this->assertSame(2, \SocialDept\AtpAppview\Invites\Models\Invite::query()->where('max_uses', 5)->count());
    }

    public function test_the_gate_off_lets_everyone_in(): void
    {
        config(['atp-appview.auth.invites.gate' => false]);

        $this->startServerSession()->assertOk();
        $this->assertTrue(Invites::admits('did:plc:anyone'));
        $this->assertNull(Invites::access(self::ALICE));
    }
}

class InviteTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}
