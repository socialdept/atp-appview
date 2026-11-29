<?php

namespace SocialDept\AtpAppview\Hosting\Local;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * Runs the reference PDS as a Docker container on 127.0.0.1. Secrets go in
 * through an env file readable by its owner only, so they never show up in
 * the process list. Commands go through the Process facade, so tests can fake them.
 */
class DockerRunner
{
    /**
     * @param  array<string, mixed>  $config  atp-appview.hosting.local
     */
    public function __construct(
        private readonly Filesystem $files,
        private readonly PdsEnvironment $environment,
        private readonly array $config,
    ) {
    }

    public function container(): string
    {
        return (string) $this->config['container'];
    }

    public function isRunning(): bool
    {
        $result = Process::run(['docker', 'inspect', '--format', '{{.State.Running}}', $this->container()]);

        return $result->successful() && trim($result->output()) === 'true';
    }

    /**
     * Starts the container in the background, restarted by Docker until stopped.
     */
    public function detach(): void
    {
        $this->guardNotRunning();
        $this->removeStopped();

        $result = Process::run($this->command(['-d', '--restart', 'unless-stopped']));

        if ($result->failed()) {
            throw new HostException('The PDS container did not start: '.trim($result->errorOutput()));
        }
    }

    /**
     * Starts the container in the foreground and returns the running process.
     */
    public function start(): InvokedProcess
    {
        $this->guardNotRunning();
        $this->removeStopped();

        return Process::forever()->start($this->command(['--rm']));
    }

    public function stop(): void
    {
        Process::timeout(60)->run(['docker', 'stop', $this->container()]);
        $this->removeStopped();
    }

    /**
     * @param  list<string>  $options
     * @return list<string>
     */
    public function command(array $options): array
    {
        $data = (string) $this->config['data_path'];
        $this->files->ensureDirectoryExists($data, 0700);

        return [
            'docker', 'run', ...$options,
            '--name', $this->container(),
            '--init',
            '--add-host', 'host.docker.internal:host-gateway',
            '--publish', '127.0.0.1:'.(int) $this->config['port'].':3000',
            '--volume', "{$data}:/pds",
            '--env-file', $this->writeEnvFile(),
            (string) $this->config['image'],
        ];
    }

    private function writeEnvFile(): string
    {
        $path = rtrim((string) $this->config['data_path'], '/').'.env';
        $lines = [];

        foreach ($this->environment->toArray() as $name => $value) {
            if (str_contains($value, "\n")) {
                throw new HostException("The PDS setting {$name} cannot hold a line break.");
            }

            $lines[] = "{$name}={$value}";
        }

        $this->files->put($path, implode("\n", $lines)."\n");
        $this->files->chmod($path, 0600);

        return $path;
    }

    private function guardNotRunning(): void
    {
        if ($this->isRunning()) {
            throw new HostException("The PDS container {$this->container()} is already running. Stop it with appview:host:stop first.");
        }
    }

    private function removeStopped(): void
    {
        Process::run(['docker', 'rm', $this->container()]);
    }
}
