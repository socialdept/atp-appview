<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Contracts\ListsInviteCodes;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\SignUp\PdsInviteCodes;

class InvitesSyncCommand extends Command
{
    protected $signature = 'appview:invites:sync';

    protected $description = 'Record the invite codes on the PDS that the app does not know yet';

    public function handle(HostManager $host, PdsInviteCodes $codes): int
    {
        $driver = $host->driver();

        if (! $driver instanceof ListsInviteCodes) {
            $this->components->error('The '.$host->getDefaultDriver().' driver cannot list invite codes.');

            return self::FAILURE;
        }

        $cursor = null;
        $seen = $added = 0;

        do {
            $page = $driver->inviteCodes($cursor);

            foreach ($page['codes'] as $code) {
                $seen++;
                $added += $codes->record($code) === null ? 0 : 1;
            }

            $cursor = $page['codes'] === [] ? null : $page['cursor'];
        } while ($cursor !== null);

        $this->components->info("Read {$seen} codes from the PDS and recorded {$added} the app did not have.");

        return self::SUCCESS;
    }
}
