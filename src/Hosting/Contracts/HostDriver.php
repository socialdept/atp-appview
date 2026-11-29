<?php

namespace SocialDept\AtpAppview\Hosting\Contracts;

use SocialDept\AtpAppview\Hosting\Data\Account;
use SocialDept\AtpAppview\Hosting\Data\AccountPage;
use SocialDept\AtpAppview\Hosting\Data\Capabilities;

/**
 * Runs the accounts on one PDS. The local driver talks to a PDS next to the
 * application. Other packages add drivers for PDSes hosted elsewhere.
 */
interface HostDriver
{
    public function capabilities(): Capabilities;

    /**
     * Make an invite code that signs up `$uses` accounts. `$forAccount` is
     * the account the code belongs to, for codes accounts pass on, which the
     * PDS records as its holder.
     */
    public function issueInvite(int $uses = 1, ?string $forAccount = null): string;

    /**
     * @param  list<string>  $codes
     */
    public function disableInvites(array $codes): void;

    public function account(string $did): ?Account;

    public function accounts(?string $cursor = null, int $limit = 100): AccountPage;

    public function takedown(string $did, ?string $reference = null): void;

    public function restore(string $did): void;

    public function delete(string $did): void;

    /**
     * Hides one record, by its URI and CID, while the rest of the account stays up.
     */
    public function takedownRecord(string $uri, string $cid, ?string $reference = null): void;

    public function restoreRecord(string $uri, string $cid): void;

    /**
     * Hides one blob, such as an image, wherever the account uses it.
     */
    public function takedownBlob(string $did, string $cid, ?string $reference = null): void;

    public function restoreBlob(string $did, string $cid): void;
}
