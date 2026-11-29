<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use SocialDept\AtpAppview\Features;
use SocialDept\AtpAppview\Hosting\Support\DisposableEmailDomains;

class EmailDomainsUpdateTest extends HostingTestCase
{
    private string $path;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->path = $this->scratch.'/disposable_email_domains.txt';
        $app['config']->set('atp-appview.hosting.proxy.disposable_email.path', $this->path);
        $app['config']->set('atp-appview.hosting.proxy.disposable_email.source', 'https://lists.example.test/blocklist.conf');
    }

    private function list(int $count, string ...$extra): string
    {
        return implode("\n", [...array_map(fn ($i) => "throwaway{$i}.example", range(1, $count)), ...$extra])."\n";
    }

    public function test_it_saves_the_newest_list_and_the_hook_reads_it(): void
    {
        Http::fake(['lists.example.test/*' => Http::response($this->list(1200, 'Brand-New-Inbox.test', '', '# a comment'))]);

        $this->artisan('appview:host:email-domains-update')
            ->expectsOutputToContain('Saved 1201 disposable email domains')
            ->assertSuccessful();

        $this->assertStringContainsString("brand-new-inbox.test\n", file_get_contents($this->path));
        $this->assertSame([], glob($this->scratch.'/*.tmp'));

        $domains = $this->app->make(DisposableEmailDomains::class);
        $this->assertTrue($domains->matches('a@brand-new-inbox.test'));
        // The download replaces the copy that ships with the package.
        $this->assertFalse($domains->matches('a@mailinator.com'));
    }

    public function test_without_a_download_the_bundled_list_is_used(): void
    {
        $this->assertTrue($this->app->make(DisposableEmailDomains::class)->matches('a@mailinator.com'));
    }

    public function test_a_download_that_is_not_a_list_is_refused(): void
    {
        @mkdir($this->scratch, 0700, true);
        file_put_contents($this->path, "kept.example\n");
        Http::fake(['lists.example.test/*' => Http::response($this->list(1200, '<html>not found</html>'))]);

        $this->artisan('appview:host:email-domains-update')
            ->expectsOutputToContain('is not a list of domains')
            ->assertFailed();

        $this->assertSame("kept.example\n", file_get_contents($this->path));
    }

    public function test_a_short_or_failed_download_is_refused(): void
    {
        Http::fake(['lists.example.test/*' => Http::sequence()->push($this->list(20))->push('', 500)]);

        $this->artisan('appview:host:email-domains-update')->expectsOutputToContain('fewer than 1000')->assertFailed();
        $this->artisan('appview:host:email-domains-update')->expectsOutputToContain('500')->assertFailed();

        $this->assertFileDoesNotExist($this->path);
    }

    public function test_the_update_and_the_invite_prune_are_scheduled_with_the_features(): void
    {
        $schedule = $this->app->make(Schedule::class);
        Features::schedule($schedule);

        $events = collect($schedule->events());
        $update = $events->filter(fn ($event) => str_contains((string) $event->command, 'appview:host:email-domains-update'));
        $prune = $events->filter(fn ($event) => str_contains((string) $event->command, 'appview:host:prune'));

        $this->assertCount(1, $update);
        $this->assertSame('0 0 * * 0', $update->first()->expression);
        $this->assertCount(1, $prune);
        $this->assertSame('0 0 * * *', $prune->first()->expression);
    }
}
