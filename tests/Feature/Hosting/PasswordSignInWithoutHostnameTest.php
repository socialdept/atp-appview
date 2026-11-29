<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

class PasswordSignInWithoutHostnameTest extends HostingTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('atp-appview.auth.frontend.password_hosts', ['https://pds.partner.test']);
        $app['config']->set('atp-appview.hosting.hostname', null);
    }

    public function test_nothing_is_added_without_a_hostname(): void
    {
        $this->assertSame(['https://pds.partner.test'], config('atp-appview.auth.frontend.password_hosts'));
    }
}
