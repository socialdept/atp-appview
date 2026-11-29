<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Orchestra\Testbench\Attributes\DefineEnvironment;

class PasswordSignInTest extends HostingTestCase
{
    protected function withAppview($app): void
    {
        $app['config']->set('atp-appview.auth.frontend.password_hosts', ['https://pds.partner.test']);
    }

    protected function turnedOff($app): void
    {
        $this->withAppview($app);
        $app['config']->set('atp-appview.hosting.password_sign_in', false);
    }

    #[DefineEnvironment('withAppview')]
    public function test_the_pds_is_added_to_the_password_hosts(): void
    {
        $this->assertSame(
            ['https://pds.partner.test', 'https://pds.example.test'],
            config('atp-appview.auth.frontend.password_hosts'),
        );
    }

    #[DefineEnvironment('turnedOff')]
    public function test_it_can_be_turned_off(): void
    {
        $this->assertSame(['https://pds.partner.test'], config('atp-appview.auth.frontend.password_hosts'));
    }

}
