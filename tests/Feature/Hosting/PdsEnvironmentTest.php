<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Local\PdsEnvironment;
use SocialDept\AtpAppview\Hosting\Local\Secrets;

class PdsEnvironmentTest extends HostingTestCase
{
    public function test_it_builds_the_pds_environment_from_config(): void
    {
        $environment = $this->app->make(PdsEnvironment::class)->toArray();
        $secrets = $this->app->make(Secrets::class);

        $this->assertSame('pds.example.test', $environment['PDS_HOSTNAME']);
        $this->assertSame('.example.test', $environment['PDS_SERVICE_HANDLE_DOMAINS']);
        $this->assertSame('https://plc.directory', $environment['PDS_DID_PLC_URL']);
        $this->assertSame('true', $environment['PDS_INVITE_REQUIRED']);
        $this->assertSame('https://bsky.network', $environment['PDS_CRAWLERS']);
        $this->assertSame('did:web:api.bsky.app', $environment['PDS_BSKY_APP_VIEW_DID']);
        $this->assertSame($secrets->plcRotationKey(), $environment['PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX']);
        $this->assertSame($secrets->adminPassword(), $environment['PDS_ADMIN_PASSWORD']);
        $this->assertArrayNotHasKey('PDS_DEV_MODE', $environment);
        $this->assertArrayNotHasKey('PDS_EMAIL_SMTP_URL', $environment);
    }

    public function test_mail_dev_mode_and_extra_settings_are_passed_on(): void
    {
        $this->app['config']->set('atp-appview.hosting.local.email', ['smtp_url' => 'smtp://mail:2525', 'from' => null]);
        $this->app['config']->set('atp-appview.hosting.local.dev_mode', true);
        $this->app['config']->set('atp-appview.hosting.local.environment', ['PDS_BLOB_UPLOAD_LIMIT' => 1024]);
        $this->app->forgetInstance(PdsEnvironment::class);

        $environment = $this->app->make(PdsEnvironment::class)->toArray();

        $this->assertSame('smtp://mail:2525', $environment['PDS_EMAIL_SMTP_URL']);
        $this->assertSame('noreply@example.test', $environment['PDS_EMAIL_FROM_ADDRESS']);
        $this->assertSame('true', $environment['PDS_DEV_MODE']);
        $this->assertSame('1024', $environment['PDS_BLOB_UPLOAD_LIMIT']);
    }

    public function test_it_needs_a_hostname_and_a_handle_domain(): void
    {
        $this->app['config']->set('atp-appview.hosting.hostname', null);
        $this->app->forgetInstance(PdsEnvironment::class);

        $this->expectException(HostException::class);

        $this->app->make(PdsEnvironment::class)->toArray();
    }
}
