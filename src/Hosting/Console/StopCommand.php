<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Local\DockerRunner;

class StopCommand extends Command
{
    protected $signature = 'appview:host:stop';

    protected $description = 'Stop the PDS for the local driver';

    public function handle(DockerRunner $runner): int
    {
        if (! $runner->isRunning()) {
            $this->components->info('The PDS is not running.');

            return self::SUCCESS;
        }

        $runner->stop();
        $this->components->info("Stopped the PDS container {$runner->container()}.");

        return self::SUCCESS;
    }
}
