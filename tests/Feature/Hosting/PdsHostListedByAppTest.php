<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

class PdsHostListedByAppTest extends HostingTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('atp-appview.pds.hosts', [['driver' => 'admin', 'url' => 'https://pds.example.test/', 'password' => 'secret']]);
    }

    public function test_a_host_the_app_lists_for_the_same_url_is_kept(): void
    {
        $this->assertSame([['driver' => 'admin', 'url' => 'https://pds.example.test/', 'password' => 'secret']], config('atp-appview.pds.hosts'));
    }
}
