<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Carbon\CarbonImmutable;
use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Data\Account;
use SocialDept\AtpAppview\Hosting\Pds\HostedPdsDriver;
use SocialDept\AtpAppview\Models\Identity;
use SocialDept\AtpAppview\Pds\Hosts;
use SocialDept\AtpAppview\Tests\Fixtures\Hosting\FakeDriver;

class PdsHostTest extends HostingTestCase
{
    public function test_the_pds_is_listed_as_a_host_the_operator_runs(): void
    {
        $this->assertContains(['driver' => 'hosted', 'url' => 'https://pds.example.test'], config('atp-appview.pds.hosts'));
        $this->assertSame(HostedPdsDriver::class, config('atp-appview.pds.drivers.hosted'));
    }

    public function test_its_accounts_count_as_hosted_here(): void
    {
        Identity::query()->insert([
            ['did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'pds' => 'https://pds.example.test', 'updated_at' => now()],
            ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social', 'pds' => 'https://morel.us-east.host.bsky.network', 'updated_at' => now()],
        ]);

        $hosts = app(Hosts::class);

        $this->assertTrue($hosts->hostsAccount('did:plc:alice'));
        $this->assertFalse($hosts->hostsAccount('did:plc:bob'));
        $this->assertInstanceOf(HostedPdsDriver::class, $hosts->for('did:plc:alice'));
    }

    public function test_a_takedown_through_the_hosts_reaches_the_pds_through_the_host_driver(): void
    {
        $driver = new FakeDriver();
        $driver->accounts['did:plc:alice'] = new Account('did:plc:alice', 'alice.example.test', null, false, 'takendown', CarbonImmutable::now());
        Host::extend('fake', fn () => $driver);
        config(['atp-appview.hosting.driver' => 'fake']);
        Identity::query()->insert(['did' => 'did:plc:alice', 'handle' => 'alice.example.test', 'pds' => 'https://pds.example.test', 'updated_at' => now()]);

        $pds = app(Hosts::class)->for('did:plc:alice');
        $pds->takedown('did:plc:alice', 'spam');
        $pds->restore('did:plc:alice');

        $this->assertSame([['account', 'did:plc:alice', true], ['account', 'did:plc:alice', false]], $driver->subjects);
        $this->assertTrue($pds->takenDown('did:plc:alice'));
    }
}
