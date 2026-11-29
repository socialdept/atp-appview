<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Support\Facades\Process;
use SocialDept\AtpAppview\AtpAppviewServiceProvider;
use SocialDept\AtpAppview\Features;
use SocialDept\AtpAppview\Tests\TestCase;
use SocialDept\AtpClient\AtpClientServiceProvider;
use SocialDept\AtpSchema\SchemaServiceProvider;
use SocialDept\AtpSpaces\AtpSpacesServiceProvider;
use SocialDept\AtpSupport\AtpSupportServiceProvider;

/**
 * The hosting feature on, with a PDS at pds.example.test whose data and
 * secrets go to a scratch folder removed after each test.
 */
abstract class HostingTestCase extends TestCase
{
    protected string $scratch;

    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir().'/atp-appview-hosting-tests-'.bin2hex(random_bytes(4));

        parent::setUp();

        $this->artisan('migrate')->run();

        // Unit tests never run Docker. The integration suite turns this off.
        if (! $this->runsRealProcesses()) {
            Process::preventStrayProcesses();
        }
    }

    protected function runsRealProcesses(): bool
    {
        return false;
    }

    protected function tearDown(): void
    {
        // Unset when a test was skipped before setUp() ran.
        if (isset($this->scratch) && is_dir($this->scratch)) {
            exec('rm -rf '.escapeshellarg($this->scratch));
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [AtpSupportServiceProvider::class, SchemaServiceProvider::class, AtpClientServiceProvider::class, AtpSpacesServiceProvider::class, AtpAppviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('atp-schema.dns_resolution.enabled', false);
        $app['config']->set('atp-appview.features', [Features::invites(), Features::hosting()]);
        $app['config']->set('atp-appview.hosting.hostname', 'pds.example.test');
        $app['config']->set('atp-appview.hosting.handle_domain', 'example.test');
        $app['config']->set('atp-appview.hosting.local.url', 'http://127.0.0.1:2583');
        $app['config']->set('atp-appview.hosting.local.data_path', $this->scratch.'/pds');
        $app['config']->set('atp-appview.hosting.local.keys_path', $this->scratch.'/keys.json');
    }
}
