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

A banned account stays refused as banned, whatever its access.

## Codes

```php
use SocialDept\AtpAppview\Facades\Invites;

$invite = Invites::issue(by: $operator, uses: 10, expiresIn: 60 * 24 * 7);   // minutes
$invite = Invites::issue(for: 'did:plc:alice');                             // only alice can use it

$invite->code;          // example-a1b2c-d3e4f
$invite->usesLeft();
```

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

When an account is deleted, it stays in the tree with everyone it brought in, and its available codes are disabled. For an account on the hosting feature's PDS that happens when the deletion is reported. For any other account, a code it held is disabled the first time someone tries it after the index has seen the account deleted.

## Codes with the hosting feature

With the [hosting feature](../hosting/README.md) on, the PDS makes every code, so a code works both ways: to make an account on the app's PDS, or to sign in with an account that already exists. The hosting feature's sign-up codes live in the same table.

- A sign-up on the PDS checks the code here first, then the PDS spends its own copy. The use is recorded (`path: sign_up`) and the new account is let in.
- A sign-in with a code records its use (`path: sign_in`). When that spends the code's last use, its copy on the PDS is disabled, so it cannot also make an account.
- A code given to or earned by an account is made on the PDS with that account as its holder, which the PDS records too.

Uses are counted in the app's table, and every sign-up is checked against that count before the PDS sees the request.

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

## Events

| Event | When | Carries |
|---|---|---|
| `InviteIssued` | a code is made | `invite` |
| `InviteRedeemed` | a code lets an account in | `invite`, `did` |
| `AccessGranted` | an account is let in, however | `access` |
| `AccessRevoked` | an account is turned away again | `access` |
| `AccountWaitlisted` | an account is turned away for the first time | `access` |
| `InvitesGiven` | an account is given codes | `did`, `invites` |
| `InvitesAllowed` | an account may earn and give codes again | `access` |
| `InvitesDenied` | an account may no longer earn or give codes | `access` |

All are in `SocialDept\AtpAppview\Invites\Events`.
