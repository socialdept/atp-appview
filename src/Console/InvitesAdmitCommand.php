<?php

namespace SocialDept\AtpAppview\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use SocialDept\AtpAppview\Invites\Invites;
use SocialDept\AtpSupport\Identity;

class InvitesAdmitCommand extends Command
{
    protected $signature = 'appview:invites:admit
        {did?* : The accounts to let in}
        {--waiting= : Let in this many from the waitlist, longest waiting first}';

    protected $description = 'Let accounts in past the invite gate';

    public function handle(Invites $invites): int
    {
        $dids = (array) $this->argument('did');

        foreach ($dids as $did) {
            if (! Identity::isDid($did)) {
                $this->components->error("{$did} is not a DID.");

                return self::FAILURE;
            }

            $invites->admit($did);
        }

        $waiting = $this->option('waiting') === null ? 0 : $invites->admitWaiting((int) $this->option('waiting'))->count();

        $count = count($dids) + $waiting;

        $this->components->info(sprintf('Let in %d %s.', $count, Str::plural('account', $count)));

        return self::SUCCESS;
    }
}
