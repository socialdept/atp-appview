<?php

namespace SocialDept\AtpAppview\Hosting\Events;

/**
 * An account's status changed on the PDS, from its firehose.
 */
abstract class AccountStatusEvent
{
    /**
     * @param  string|null  $status  Why an inactive account is inactive: takendown, suspended, deactivated, deleted
     */
    public function __construct(
        public readonly string $did,
        public readonly bool $active,
        public readonly ?string $status,
        public readonly ?int $seq,
    ) {
    }
}
