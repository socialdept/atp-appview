<?php

namespace SocialDept\AtpAppview\Tests\Feature\Auth;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use SocialDept\AtpAppview\AtpAppviewServiceProvider;
use SocialDept\AtpAppview\Auth\FrontendAuth;
use SocialDept\AtpAppview\Tests\TestCase;
use SocialDept\AtpClient\AtpClientServiceProvider;
use SocialDept\AtpClient\Auth\AuthorizationServerDiscovery;
use SocialDept\AtpClient\Data\AuthorizationServerMetadata;
use SocialDept\AtpSupport\AtpSupportServiceProvider;
use SocialDept\AtpSupport\Data\DidDocument;
use SocialDept\AtpSupport\Facades\Resolver;

class PasswordSignInTest extends TestCase
{
    protected const ALICE = 'did:plc:alice';

    protected function getPackageProviders($app): array
    {
        return [AtpSupportServiceProvider::class, AtpClientServiceProvider::class, AtpAppviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function tearDown(): void
    {
        FrontendAuth::flushPasswordSignIn();

        parent::tearDown();
    }

    protected function knowAlice(string $pds = 'https://pds.example', ?string $entryway = null): void
    {
        $discovery = $this->mock(AuthorizationServerDiscovery::class);

        if ($entryway === null) {
            $discovery->shouldReceive('discover')->andThrow(new RuntimeException('no metadata'));
        } else {
            $discovery->shouldReceive('discover')->with($pds)->andReturn(new AuthorizationServerMetadata(
                issuer: $entryway,
                authorizationEndpoint: "{$entryway}/oauth/authorize",
                tokenEndpoint: "{$entryway}/oauth/token",
                parEndpoint: "{$entryway}/oauth/par",
                pdsEndpoint: $pds,
            ));
        }

        Resolver::shouldReceive('resolveDid')->with(self::ALICE, false)->andReturn(DidDocument::fromArray([
            'id' => self::ALICE,
            'alsoKnownAs' => ['at://alice.example.social'],
            'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $pds]],
        ]));
        Resolver::shouldReceive('handleToDid')->with('alice.example.social')->andReturn(self::ALICE);
    }

    public function test_the_route_registers_with_the_other_sign_in_routes(): void
    {
        $this->assertTrue(Route::has('atp.password.account'));
        $this->assertSame('/password/account', route('atp.password.account', absolute: false));
    }

    public function test_an_account_on_a_listed_pds_signs_in_with_a_password(): void
    {
        config()->set('atp-appview.auth.frontend.password_hosts', ['https://pds.example/']);
        $this->knowAlice();

        $this->postJson('/password/account', ['identifier' => ' @Alice.Example.Social '])
            ->assertOk()
            ->assertExactJson([
                'password' => true,
                'account' => ['did' => self::ALICE, 'pds' => 'https://pds.example', 'handle' => 'alice.example.social', 'entryway' => 'https://pds.example'],
            ]);
    }

    public function test_a_did_is_looked_up_directly(): void
    {
        config()->set('atp-appview.auth.frontend.password_hosts', ['https://pds.example']);
        $this->knowAlice();

        $this->postJson('/password/account', ['identifier' => self::ALICE])
            ->assertOk()
            ->assertJsonPath('password', true)
            ->assertJsonPath('account.did', self::ALICE);
    }

    public function test_an_account_elsewhere_signs_in_with_oauth(): void
    {
        config()->set('atp-appview.auth.frontend.password_hosts', ['https://pds.example']);
        $this->knowAlice('https://elsewhere.example');

        $this->postJson('/password/account', ['identifier' => 'alice.example.social'])
            ->assertOk()
            ->assertExactJson(['password' => false]);
    }

    public function test_a_listed_entryway_covers_the_pdses_behind_it(): void
    {
        config()->set('atp-appview.auth.frontend.password_hosts', ['https://bsky.social']);
        $this->knowAlice('https://morel.us-east.host.bsky.network', 'https://bsky.social/');

        $this->postJson('/password/account', ['identifier' => 'alice.example.social'])
            ->assertOk()
            ->assertJsonPath('password', true)
            ->assertJsonPath('account.pds', 'https://morel.us-east.host.bsky.network')
            ->assertJsonPath('account.entryway', 'https://bsky.social');
    }

    public function test_the_check_decides_from_the_did_the_pds_and_the_entryway(): void
    {
        $seen = null;
        FrontendAuth::passwordSignIn(function (string $did, string $pds, string $entryway) use (&$seen) {
            $seen = [$did, $pds, $entryway];

            return true;
        });
        $this->knowAlice('https://morel.us-east.host.bsky.network', 'https://bsky.social');

        $this->postJson('/password/account', ['identifier' => 'alice.example.social'])->assertJsonPath('password', true);

        $this->assertSame([self::ALICE, 'https://morel.us-east.host.bsky.network', 'https://bsky.social'], $seen);
    }

    public function test_a_two_argument_check_still_works(): void
    {
        FrontendAuth::passwordSignIn(fn (string $did, string $pds) => $pds === 'https://pds.example');
        $this->knowAlice();

        $this->postJson('/password/account', ['identifier' => 'alice.example.social'])->assertJsonPath('password', true);
    }

    public function test_nothing_signs_in_with_a_password_by_default(): void
    {
        $this->knowAlice();

        $this->postJson('/password/account', ['identifier' => 'alice.example.social'])->assertExactJson(['password' => false]);
    }

    public function test_an_account_that_cannot_be_found_says_so(): void
    {
        Resolver::shouldReceive('handleToDid')->andThrow(new RuntimeException('nope'));

        $this->postJson('/password/account', ['identifier' => 'nobody.example.social'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Could not find that account.');

        $this->postJson('/password/account', [])->assertStatus(422)->assertJsonValidationErrors('identifier');
    }
}
