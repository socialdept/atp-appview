<?php

namespace SocialDept\AtpAppview\Hosting\Data;

use Carbon\CarbonImmutable;

/**
 * An account on the PDS, as the PDS reports it.
 */
final readonly class Account
{
    public function __construct(
        public string $did,
        public ?string $handle,
        public ?string $email,
        public bool $active,
        public ?string $status,
        public ?CarbonImmutable $createdAt,
        public ?string $inviteCode = null,
        // When the account confirmed its email with the code the PDS sent, or null.
        public ?CarbonImmutable $emailConfirmedAt = null,
    ) {
    }

    public function isTakenDown(): bool
    {
        return $this->status === 'takendown';
    }
}
