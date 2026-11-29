<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Local\DockerRunner;
use SocialDept\AtpAppview\Hosting\Local\Secrets;

class ServeCommand extends Command
{
    protected $signature = 'appview:host:serve
        {--detach : Start the PDS in the background, restarted by Docker until appview:host:stop}';

    protected $description = 'Run the PDS for the local driver';

    public function handle(DockerRunner $runner, Secrets $secrets): int
    {
        try {
            if (! $secrets->exists()) {
                $secrets->jwtSecret();
                $this->components->info("Made the PDS secrets at {$secrets->path()}. Back this file up: it controls every account's identity.");
            }

            if ($this->option('detach')) {
                $runner->detach();
                $this->components->info("The PDS is running in container {$runner->container()}.");

                return self::SUCCESS;
            }

            $process = $runner->start();
        } catch (HostException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->trap([SIGINT, SIGTERM], fn () => $runner->stop());

        $result = $process->wait(function (string $type, string $output) {
            $this->output->write($output);
        });

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }
}
