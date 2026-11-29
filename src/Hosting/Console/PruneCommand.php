<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\HostManager;

class PruneCommand extends Command
{
    protected $signature = 'appview:host:prune';

    protected $description = 'Disable expired invites on the PDS and forget old ones';

    public function handle(HostManager $host): int
    {
        $result = $host->signUps()->prune((int) config('atp-appview.hosting.sign_up.delete_disabled_after_days', 30));

        $this->components->info("Disabled {$result['disabled']} expired invites. Deleted {$result['deleted']} old ones.");

        return self::SUCCESS;
    }
}
