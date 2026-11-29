# Invites and claims

## Issuing invites ahead of time

In `invite-only` mode people bring a code someone gave them. An admin, a support tool or an existing user issues it:

```php
use SocialDept\AtpAppview\Facades\Host;

$invite = Host::invites()->issue(by: $inviter);

$invite->code;
$invite->expires_at;
```

| Argument | What it is |
|---|---|
| `by` | Who invited. Stored on the invite, which gives an invite tree. |
| `expiresIn` | Minutes until it expires, instead of `hosting.sign_up.invite_expires_after` (`ATP_APPVIEW_HOSTING_ISSUED_INVITE_EXPIRES_AFTER`, 7 days). |
| `for` | The user it is meant for, when already known. A claim with any other user is then refused. |

`managed` mode takes issued codes too. `open` and `closed` refuse to issue them, since the PDS takes no code in `open` mode and nobody signs up in `closed` mode.

The person then signs up with `Host::signUp()->withCode($code)`. See [Signing up](signing-up.md).

## Claiming accounts

A claim links an account on the PDS to the app user it belongs to, in `atp_host_accounts`:

```php
use SocialDept\AtpAppview\Hosting\Exceptions\ClaimRefused;

$hosted = Host::claim($did, $user);   // a HostedAccount

$hosted->user;     // the app user
$hosted->invite;   // the invite it signed up with
```

The PDS records which code each account signed up with, so the claim requires one of the app's own invites, and when the invite was issued for a user, that same user. It throws `ClaimRefused` for:

- a DID the PDS does not have
- an account that signed up without one of the app's invites (in `open` mode it is linked to the user given)
- an invite issued for another user
- an account already linked to someone else

Claiming again returns the same link. A claim fires `AccountClaimed` with the `HostedAccount`.

With the proxy in place, the `InviteGating` hook claims each account at sign-up, linked to the user its invite was issued for. When the app only makes users at first sign-in, the account is claimed with no user, and takes its user on the next `Host::claim($did, $user)`. Apps that run without the proxy call `claim()` themselves when the person comes back.

## Cleaning up

`appview:host:prune` runs daily with [`Features::schedule()`](../getting-started/features.md), or on a schedule of the app's own. It disables expired, unclaimed codes on the PDS, so a request that skips the app cannot use them, and deletes them from `atp_host_invites` `hosting.sign_up.delete_disabled_after_days` (`ATP_APPVIEW_HOSTING_DELETE_DISABLED_INVITES_AFTER_DAYS`, 30) days later.
