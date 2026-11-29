<?php

namespace SocialDept\AtpAppview\Invites\Listeners;

use SocialDept\AtpAppview\Ingest\TapAdmin;
use SocialDept\AtpAppview\Invites\Events\AccessGranted;
use SocialDept\AtpAppview\Invites\Invites;
use SocialDept\AtpAppview\Invites\Models\Access;
use Throwable;

/**
 * Asks Tap to send an account's records again once it is let in, when the
 * index left them out while it had no access.
 */
class FetchRecordsOnceAdmitted
{
    public function __construct(private readonly Invites $invites)
    {
    }

    public function handle(AccessGranted $event): void
    {
        // Accounts let in as hosted or existing are let in the first time
        // they are seen, so none of their records were left out.
        if (! $this->invites->ingestsAdmittedOnly() || in_array($event->access->via, [Access::VIA_HOSTED, Access::VIA_EXISTING], true)) {
            return;
        }

        try {
            app(TapAdmin::class)->resyncRepo($event->access->did);
        } catch (Throwable) {
            // appview:reconcile brings the account back in step anyway.
        }
    }
}
