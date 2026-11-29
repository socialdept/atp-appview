# Sign-up modes

`hosting.sign_up.mode` (`ATP_APPVIEW_HOSTING_SIGN_UP`) decides who can make an account on the PDS:

| Mode | Who can sign up | The PDS requires an invite | Codes come from |
|---|---|---|---|
| `open` | Anyone, including scripts that call the PDS directly | no | nowhere |
| `managed` (default) | Anyone, through the app only | yes | the app, one per sign-up |
| `invite-only` | Only people someone invited | yes | `Host::invites()->issue()`, ahead of time |
| `closed` | Nobody. Existing accounts keep working | yes | nowhere |

`managed` stops scripted sign-ups. The PDS requires an invite code, and the app issues a single-use one only to people who reached its own sign-up step, after whatever checks it runs first, such as a captcha or rate limits.

```php
use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Facades\Host;

Host::signUpMode() === SignUpMode::Managed;
Host::signUpMode()->requiresInvite();   // true for every mode but open
```

## What each mode allows

| | `open` | `managed` | `invite-only` | `closed` |
|---|---|---|---|---|
| `Host::signUp()` | a link with no code | issues a code, or takes one the person brought | needs a code the person brought | refused |
| `Host::invites()->issue()` | refused | yes | yes | refused |
| `Host::claim()` without one of the app's codes | links any account | refused | refused | refused |

Refusals throw `SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused`, whose message can be shown to the person: "Sign-ups are closed.", "Sign-ups need an invite code.", "The invite code does not exist.", "The invite code has expired." or "The invite code has already been used."

## Switching modes

Only `open` changes the PDS's own settings, since the PDS stops asking for invite codes. Switching to or from `open` needs a restart with `appview:host:serve`. Switching between the other three takes effect immediately.

With the proxy in place, the [`InviteGating` hook](../pds/hooks.md#invitegating) applies the mode on `createAccount` before the PDS sees it.
