# Drivers

A driver is how the package talks to the PDS: invites, account lookups, takedowns and deletion. The `local` driver ships with atp-appview and drives the reference PDS through its admin API. Sign-up rules, invite expiry and the links to app users live above the driver, so a driver only has to make the PDS calls.

## The contract

```php
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;

interface HostDriver
{
    public function capabilities(): Capabilities;

    public function issueInvite(int $uses = 1, ?string $forAccount = null): string;
    public function disableInvites(array $codes): void;
    public function account(string $did): ?Account;
    public function accounts(?string $cursor = null, int $limit = 100): AccountPage;

    public function takedown(string $did, ?string $reference = null): void;
    public function restore(string $did): void;
    public function delete(string $did): void;

    public function takedownRecord(string $uri, string $cid, ?string $reference = null): void;
    public function restoreRecord(string $uri, string $cid): void;
    public function takedownBlob(string $did, string $cid, ?string $reference = null): void;
    public function restoreBlob(string $did, string $cid): void;
}
```

The `Host` facade passes these through to the configured driver:

```php
use SocialDept\AtpAppview\Facades\Host;

$account = Host::account('did:plc:...');

$account->handle;
$account->email;
$account->active;
$account->status;             // takendown, suspended, deactivated, deleted, or null
$account->inviteCode;         // the code it signed up with
$account->emailConfirmedAt;   // when it confirmed its email, or null
$account->isTakenDown();

$page = Host::accounts(limit: 100);
$page->accounts;
$page->hasMore();             // then Host::accounts($page->cursor)
```

Deactivating an account is the account's own choice in AT Protocol, so the contract leaves it out.

A driver that can list every invite code on its PDS also implements `Hosting\Contracts\ListsInviteCodes`, for `appview:invites:sync`. The local driver does. Without it, the sync says the driver cannot list codes, and everything else works.

```php
public function inviteCodes(?string $cursor = null, int $limit = 500): array;   // ['codes' => [...], 'cursor' => ?string]
```

## Capabilities

Not every PDS can do every action. `capabilities()` says which ones a driver supports, so the app can hide what it cannot do:

```php
use SocialDept\AtpAppview\Hosting\Enums\Action;

if (Host::capabilities()->supports(Action::TakedownBlob)) {
    // show the button
}
```

The actions are `IssueInvite`, `DisableInvites`, `ListAccounts`, `Takedown`, `Restore`, `Delete`, `TakedownRecord` and `TakedownBlob`. Calling an action the driver does not support throws `UnsupportedAction`. The local driver supports all of them.

## Adding a driver

Register it from a service provider, the way Scout and the filesystem take drivers, then name it in `hosting.driver` (`ATP_APPVIEW_HOSTING_DRIVER`):

```php
use SocialDept\AtpAppview\Facades\Host;

Host::extend('acme', fn ($app) => new AcmeDriver(config('services.acme.key')));
```

A managed host's own package registers its driver when it is installed.

## When you outgrow your own server

Running the PDS next to the app costs nothing beyond the server. It also makes the app the operator of a PDS, responsible for keeping every account online and backed up, and for handling abuse reports, takedown requests and legal notices about what people post.

When that is more than the app wants to carry, [Protobase](https://protobase.at) runs the PDS instead. It is managed PDS hosting, from the team behind this package, in private beta:

- each PDS runs in an isolated container, with automated backups and S3-compatible blob storage
- custom domains, verified through DNS, with TLS issued automatically
- moderation built for an operator: labeler subscriptions, workflows that act on labels, review cases, and takedowns of one account or many from a dashboard

### Moving the PDS

The PDS's hostname does not change, so the move needs no identity changes and accounts keep their sessions:

1. Export the PDS's data directory, its secrets file and its keys.
2. Import them on the new host, keeping the same hostname.
3. Point DNS for the hostname and `*.<handle domain>` at the new host.
4. Install the host's driver package, and change `ATP_APPVIEW_HOSTING_DRIVER` and its credentials.

> [!NOTE]
> Protobase's driver for this package is not released yet. Until it is, a PDS moved to Protobase is managed from Protobase's own dashboard.

DID documents do not change, so there are no PLC operations, and sessions keep working because the signing secrets move with the data.
