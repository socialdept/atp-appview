<?php

namespace SocialDept\AtpAppview\Tests\Fixtures\Hosting;

use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Data\Account;
use SocialDept\AtpAppview\Hosting\Data\AccountPage;
use SocialDept\AtpAppview\Hosting\Data\Capabilities;

/**
 * A PDS in memory: invites, the accounts that used them, and the calls made.
 */
class FakeDriver implements HostDriver, \SocialDept\AtpAppview\Hosting\Contracts\ListsInviteCodes
{
    /** @var list<array<string, mixed>> Codes the PDS lists, in pages of two */
    public array $codes = [];

    /** @var list<string> */
    public array $issued = [];

    /** @var list<string> */
    public array $disabled = [];

    /** @var array<string, Account> */
    public array $accounts = [];

    private readonly Capabilities $capabilities;

    public function __construct(?Capabilities $capabilities = null)
    {
        $this->capabilities = $capabilities ?? Capabilities::all();
    }

    public function signUpWith(string $code, string $did, string $handle): void
    {
        $this->accounts[$did] = new Account($did, $handle, null, true, null, null, $code);
    }

    public function capabilities(): Capabilities
    {
        return $this->capabilities;
    }

    /** @var list<array{0: int, 1: string|null}> */
    public array $issuedFor = [];

    public function issueInvite(int $uses = 1, ?string $forAccount = null): string
    {
        $this->issuedFor[] = [$uses, $forAccount];

        return $this->issued[] = 'code-'.(count($this->issued) + 1);
    }

    public function inviteCodes(?string $cursor = null, int $limit = 500): array
    {
        $offset = (int) $cursor;
        $page = array_slice($this->codes, $offset, 2);

        return ['codes' => $page, 'cursor' => $offset + 2 < count($this->codes) ? (string) ($offset + 2) : null];
    }

    public function disableInvites(array $codes): void
    {
        array_push($this->disabled, ...$codes);
    }

    public function account(string $did): ?Account
    {
        return $this->accounts[$did] ?? null;
    }

    public function accounts(?string $cursor = null, int $limit = 100): AccountPage
    {
        return new AccountPage(array_values($this->accounts), null);
    }

    public function delete(string $did): void
    {
        unset($this->accounts[$did]);
    }

    /** @var list<array{0: string, 1: string, 2: bool}> */
    public array $subjects = [];

    public function takedown(string $did, ?string $reference = null): void
    {
        $this->subjects[] = ['account', $did, true];
    }

    public function restore(string $did): void
    {
        $this->subjects[] = ['account', $did, false];
    }

    public function takedownRecord(string $uri, string $cid, ?string $reference = null): void
    {
        $this->subjects[] = ['record', "{$uri}#{$cid}", true];
    }

    public function restoreRecord(string $uri, string $cid): void
    {
        $this->subjects[] = ['record', "{$uri}#{$cid}", false];
    }

    public function takedownBlob(string $did, string $cid, ?string $reference = null): void
    {
        $this->subjects[] = ['blob', "{$did}/{$cid}", true];
    }

    public function restoreBlob(string $did, string $cid): void
    {
        $this->subjects[] = ['blob', "{$did}/{$cid}", false];
    }
}
