<?php

namespace SocialDept\AtpAppview\Hosting\Pds;

use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Pds\Contracts\PdsDriver;

/**
 * The hosting feature's own PDS, listed in atp-appview.pds.hosts, so the
 * rest of the package treats its accounts as hosted here: takedowns from an
 * identity's page reach the PDS through whichever HostDriver runs it, with
 * no admin password copied into config.
 */
class HostedPdsDriver implements PdsDriver
{
    public function __construct(
        private readonly HostManager $host,
    ) {
    }

    public function takedown(string $did, string $ref): void
    {
        $this->host->takedown($did, $ref);
    }

    public function restore(string $did): void
    {
        $this->host->restore($did);
    }

    public function takenDown(string $did): bool
    {
        return $this->host->account($did)?->isTakenDown() ?? false;
    }
}
