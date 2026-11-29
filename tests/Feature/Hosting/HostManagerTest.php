<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use SocialDept\AtpAppview\Facades\Host;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Data\Capabilities;
use SocialDept\AtpAppview\Hosting\Enums\Action;
use SocialDept\AtpAppview\Hosting\Local\LocalDriver;

class HostManagerTest extends HostingTestCase
{
    public function test_the_local_driver_is_the_default(): void
    {
        $this->assertInstanceOf(LocalDriver::class, Host::driver());
        $this->assertTrue(Host::capabilities()->supports(Action::Delete));
    }

    public function test_other_packages_can_add_a_driver(): void
    {
        $driver = $this->createStub(HostDriver::class);
        $driver->method('capabilities')->willReturn(new Capabilities(Action::Takedown));

        Host::extend('managed', fn () => $driver);
        $this->app['config']->set('atp-appview.hosting.driver', 'managed');

        $this->assertSame($driver, Host::driver());
        $this->assertTrue(Host::capabilities()->supports(Action::Takedown));
        $this->assertFalse(Host::capabilities()->supports(Action::Delete));
    }
}
