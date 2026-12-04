# Invites

An invite gate lets an app open to Atmosphere accounts a few at a time. With the gate on, an account needs access to sign in and to call the app as a viewer. It gets access by redeeming an invite code, from an operator, or automatically, and every account turned away is kept on a waitlist.

Invites are part of auth. The codes, their tables and the commands are always there, and the gate is off until `ATP_APPVIEW_INVITES_GATE=true`, so an app can make codes, and accounts can hold and pass them on, before it turns the gate on.

## Settings

Under `auth.invites` in `config/atp-appview.php`:

| Setting | Env | Default | What it does |
|---|---|---|---|
| `gate` | `ATP_APPVIEW_INVITES_GATE` | `false` | Accounts need access to sign in and act as a viewer |
| `admit_existing` | | `true` | Users the app already has are let in the first time they are seen |
| `admit_hosted` | | `true` | Accounts on the [hosting feature](../hosting/README.md)'s PDS are let in, since they needed a code to sign up |
| `waitlist` | | `true` | Accounts turned away are recorded as waiting |
| `earn_every` | `ATP_APPVIEW_INVITES_EARN_EVERY` | `null` | How often each account that is let in earns a code to pass on, as `14 days`. Null earns none |
| `earn_since` | `ATP_APPVIEW_INVITES_EARN_SINCE` | `null` | A date earning counts from, when later than the day the account was let in |
| `max_available` | `ATP_APPVIEW_INVITES_MAX_AVAILABLE` | `5` | Available earned codes an account can hold at once |
| `ingest` | `ATP_APPVIEW_INVITES_INGEST` | `all` | With the gate on, `admitted` leaves the records of accounts without access out of the index. See [The index](#the-index) |
| `xrpc` | | all off | NSIDs for the [XRPC methods](#xrpc-methods) |
| `prefix` | `ATP_APPVIEW_INVITES_PREFIX` | the app's name | What the app's codes start with, as `example-a1b2c-d3e4f` |

## Upgrading from v0.4.15

v0.4.15 shipped invites as a feature. Since v0.5.0 they are part of auth:

- `Features::invites()` does nothing now and can come out of `atp-appview.features`.
- A published `config/atp-appview/invites.php` is no longer read. Move its settings under `auth.invites` in `config/atp-appview.php`. The env names are the same.
- The tables and the migrations that made them are unchanged.

## Where the gate applies

| Place | What happens without access |
|---|---|
| Starting a server session (frontend mode) | 403 with `error: InviteRequired`. The account is added to the waitlist |
| The `atp` guard, for sessions and service auth | The account is no viewer, so methods that need one answer 401 |
| The `atp.admitted` middleware | 403, for the app's own routes and its own sign-in in backend mode |

A banned account is refused as banned, whatever its access.

## Codes

```php
use SocialDept\AtpAppview\Facades\Invites;

$invite = Invites::issue(by: $operator, uses: 10, expiresIn: 60 * 24 * 7);   // minutes
$invite = Invites::issue(for: 'did:plc:alice');                             // only alice can use it

$invite->code;          // example-a1b2c-d3e4f
$invite->usesLeft();

Invites::disable($invite);                  // or by its code
```

Disabling a code stops it being used to sign in, and, with the hosting feature, disables its copy on the PDS so it cannot make an account there either. Accounts it already let in keep their access.

From the command line:

```sh
php artisan appview:invites:issue --count=5 --uses=1 --expires=10080
```

A code is refused, with a message the person can read, when it does not exist, has expired, was disabled, has no uses left, or is for another account. `InviteRefused` carries the message.

## Signing in with a code

In frontend mode, the browser starts the server session after the account signs in at its own PDS. Behind the gate, that start throws `InviteRequiredError`. The account is still signed in at its PDS, so the page asks for a code and calls `redeem()`, which starts the session again with it:

```js
import { InviteRefusedError, InviteRequiredError, signInWithPassword } from '@socialdept/atp-appview';

try {
    await signInWithPassword({ identifier, password });
} catch (error) {
    if (error instanceof InviteRequiredError) {
        // Show a code field, then:
        await error.redeem(code);   // throws InviteRefusedError with the reason
    }
}
```

`handleCallback()` after an OAuth sign-in throws the same error, on the page the sign-in returns to. In a popup sign-in, the page that opened the popup only gets the gate's message, so an app behind the gate signs in with a redirect. `InviteRefusedError` extends `InviteRequiredError`, so a page that catches the latter handles both.

In backend mode, the app's own sign-in redeems on the server:

```php
use SocialDept\AtpAppview\Invites\Exceptions\InviteRefused;

try {
    Invites::redeem($request->input('invite'), $did, $handle);
} catch (InviteRefused $e) {
    return back()->withErrors(['invite' => $e->getMessage()]);
}
```

## Codes accounts hold

People can invite others with codes of their own: codes they earn on an interval, and codes an operator gives them. Either kind belongs to the account (`owner_did`), so every account it brings in is recorded under it.

```php
Invites::of('did:plc:alice');                         // alice's available codes, making any she has earned since the last read
Invites::give('did:plc:alice', count: 3, uses: 1);    // three codes for alice to pass on
Invites::deny('did:plc:alice');                       // she earns no more, and her available codes are disabled
Invites::allow('did:plc:alice');                      // she earns again
```

With `earn_every` set, an account earns one code per interval since it was let in, or since `earn_since` when that is later, and never holds more than `max_available` available earned codes. Codes are made when they are read, so nothing runs on a schedule. Given codes do not count toward what an account earns. With the gate off, an account starts earning the first time its codes are read.

When an account is deleted, it is kept in the tree with everyone it brought in, and its available codes are disabled. For an account on the hosting feature's PDS that happens when the deletion is reported. For any other account, a code it held is disabled the first time someone tries it after the index has seen the account deleted.

## Codes with the hosting feature

With the [hosting feature](../hosting/README.md) serving a PDS (on, with `hosting.hostname` set), the PDS makes every code, so a code works both ways: to make an account on the app's PDS, or to sign in with an account that already exists. The hosting feature's sign-up codes live in the same table.

- A sign-up on the PDS checks the code here first, then the PDS spends its own copy. The use is recorded (`path: sign_up`) and the new account is let in.
- A sign-in with a code records its use (`path: sign_in`). When that spends the code's last use, its copy on the PDS is disabled, so it cannot also make an account.
- A code given to or earned by an account is made on the PDS with that account as its holder, which the PDS records too.

Uses are counted in the app's table, and every sign-up is checked against that count before the PDS sees the request.

Codes made on the PDS without the app, such as an operator's with `pdsadmin`, are recorded two ways, so they work like the app's own and their sign-ups land in the tree:

- **When an account lists its codes** through the PDS (`com.atproto.server.getAccountInviteCodes`), the [`RecordAccountInviteCodes` hook](../pds/hooks.md#recordaccountinvitecodes) records the ones the app does not have.
- **`php artisan appview:invites:sync`** reads every code on the PDS and records the ones the app does not have, with their uses. A code for no account is recorded as the app's own (`issued`), one made for an account by the operator as a gift, and one an account earned on the PDS's own interval as earned.

An account a recorded code signed up is let in through it, unless it already has a row in `atp_access`, so a revoked account is not let in again.

## Access and the waitlist

```php
Invites::admits('did:plc:bob');                      // whether bob may sign in
Invites::admit('did:plc:bob');                       // let in without a code
Invites::waiting()->oldest()->limit(50)->get();      // the waitlist, longest waiting first
Invites::admitWaiting(50);                           // let the next 50 in
Invites::revoke('did:plc:bob');                      // turned away again
Invites::revoke('did:plc:bob', by: $operator, takedown: true, reason: 'Spam');   // and taken down on the hosting PDS
```

```sh
php artisan appview:invites:admit did:plc:bob
php artisan appview:invites:admit --waiting=50
```

Each account's row in `atp_access` says how it got in (`via`): `invite`, `operator`, `existing`, `hosted` or `waitlist`, with the code it used. A revoked account cannot redeem another code.

## The invite tree

Every account that came in on another account's code sits under that account. `tree()` reads it both ways:

```php
$tree = Invites::tree('did:plc:dave');

$tree->invite();        // the code dave came in on
$tree->invitedBy();     // the account holding it, null for an app or operator code
$tree->ancestors();     // everyone above dave, nearest first
$tree->invitees();      // the access rows of the accounts dave brought in
$tree->descendants();   // everyone below dave, depth first
```

A branch is everyone below an account, to act on together, as for a wave of spam accounts that came in through one account's codes:

```php
Invites::branch('did:plc:bob')->dids();                                       // depth first, bob left out
Invites::branch('did:plc:bob')->deny();                                       // nobody in it earns or holds codes
Invites::branch('did:plc:bob')->withRoot()->revoke($moderator, 'Spam wave');  // bob and everyone below him
Invites::branch('did:plc:bob')->revoke(reason: 'Spam wave', takedown: true);   // and taken down on the hosting PDS
```

With the hosting feature, `Host::moderation()->account($did)->denyInvites()` and `allowInvites()` do the same as `deny()` and `allow()`, and write the action to the [moderation log](../pds/moderation.md#the-log).

## The index

With the gate on and `ingest` set to `admitted`, records from accounts without access are dropped before they are indexed, the way records of banned accounts are. An account that is let in later, with a code, by an operator or off the waitlist, has its records fetched again from Tap. Accounts let in as hosted or existing are let in the first time they are seen, so none of their records are dropped.

Records indexed before the setting changed are not removed.

## XRPC methods

Three methods let a client read and redeem codes for its account, through the account's PDS with service auth or with the app's own session. Each is off until the app gives it an NSID in its own namespace:

```php
// config/atp-appview.php, under auth.invites
'xrpc' => [
    'get_codes' => 'com.example.invite.getCodes',
    'redeem' => 'com.example.invite.redeemCode',
    'get_access' => 'com.example.invite.getAccess',
],
```

| Key | Type | Auth | What it answers |
|---|---|---|---|
| `get_codes` | query | `Required` | `codes`: the account's available codes, making any it has earned first. Each has `code`, `source`, `available`, `maxUses`, `createdAt`, `expiresAt` when it expires, and `uses` with `usedBy` and `usedAt` |
| `redeem` | procedure | `Identified` | Takes `code`, lets the account in, and answers `state` and `via`. A refused code answers 400 with `InvalidInviteCode` and the reason |
| `get_access` | query | `Identified` | `gated`, `state` (`admitted`, `waiting`, `revoked` or `none`), `via`, `admittedAt`, `invitedBy` and `invitesAllowed` |

`redeem` and `get_access` use [`Auth::Identified`](../serving/xrpc.md), which serves accounts the gate keeps out, since those are the accounts they are for. A banned account is still refused. A service calling as itself is refused by all three, since only accounts hold codes.

## Events

| Event | When | Carries |
|---|---|---|
| `InviteIssued` | a code is made | `invite` |
| `InviteDisabled` | a code is disabled | `invite` |
| `InviteRedeemed` | a code lets an account in | `invite`, `did` |
| `AccessGranted` | an account is let in, however | `access` |
| `AccessRevoked` | an account is turned away again | `access` |
| `AccountWaitlisted` | an account is turned away for the first time | `access` |
| `InvitesGiven` | an account is given codes | `did`, `invites` |
| `InvitesAllowed` | an account may earn and give codes again | `access` |
| `InvitesDenied` | an account may no longer earn or give codes | `access` |

All are in `SocialDept\AtpAppview\Invites\Events`.
