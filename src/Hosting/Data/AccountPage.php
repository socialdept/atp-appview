<?php

namespace SocialDept\AtpAppview\Hosting\Data;

/**
 * One page of the PDS's accounts, with the cursor for the next one.
 */
final readonly class AccountPage
{
    /**
     * @param  list<Account>  $accounts
     */
    public function __construct(
        public array $accounts,
        public ?string $cursor,
    ) {
    }

    public function hasMore(): bool
    {
        return $this->cursor !== null;
    }
}
