<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Labels\Labels;

class LabelsBackfillCommand extends Command
{
    protected $signature = 'appview:host:labels-backfill
        {labeler? : Only this labeler\'s DID}';

    protected $description = 'Fetch the labels followed labelers already hold on the PDS\'s accounts and records';

    public function handle(Labels $labels): int
    {
        try {
            $result = $labels->backfill($this->argument('labeler'));
        } catch (HostException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Stored {$result['applied']} labels and removed {$result['removed']}.");

        return self::SUCCESS;
    }
}
