<?php

namespace SocialDept\AtpAppview\Tests\Feature\Hosting;

use Illuminate\Support\Facades\Process;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Local\DockerRunner;
use SocialDept\AtpAppview\Hosting\Local\Secrets;

class DockerRunnerTest extends HostingTestCase
{
    public function test_the_pds_listens_on_localhost_and_gets_its_secrets_from_a_private_file(): void
    {
        $command = $this->app->make(DockerRunner::class)->command(['-d']);
        $secrets = $this->app->make(Secrets::class);
        $envFile = $this->scratch.'/pds.env';

        $this->assertContains('127.0.0.1:2583:3000', $command);
        $this->assertContains($this->scratch.'/pds:/pds', $command);
        $this->assertContains($envFile, $command);
        $this->assertSame(0600, fileperms($envFile) & 0777);
        $this->assertStringContainsString('PDS_ADMIN_PASSWORD='.$secrets->adminPassword(), file_get_contents($envFile));

        foreach ($command as $argument) {
            $this->assertStringNotContainsString($secrets->adminPassword(), $argument);
            $this->assertStringNotContainsString($secrets->plcRotationKey(), $argument);
        }
    }

    public function test_it_refuses_to_start_a_second_pds(): void
    {
        Process::fake(['*inspect*' => Process::result('true')]);

        $this->expectException(HostException::class);
        $this->expectExceptionMessage('already running');

        $this->app->make(DockerRunner::class)->detach();
    }

    public function test_serve_detach_starts_the_container(): void
    {
        Process::fake([
            '*inspect*' => Process::result('', exitCode: 1),
            '*' => Process::result(),
        ]);

        $this->artisan('appview:host:serve', ['--detach' => true])
            ->expectsOutputToContain('Back this file up')
            ->expectsOutputToContain('The PDS is running in container atp-appview-pds')
            ->assertSuccessful();

        Process::assertRan(fn ($process) => is_array($process->command) && array_slice($process->command, 0, 5) === ['docker', 'run', '-d', '--restart', 'unless-stopped']);
    }
}
