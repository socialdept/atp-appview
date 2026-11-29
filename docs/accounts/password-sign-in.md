# Password sign-in

The app runs the PDS, so it signs those accounts in directly, as Bluesky's app does with Bluesky's service. Accounts on the PDS sign in to the app with their password, in the app's own sign-in form, and never see the PDS as a provider or a server to pick. Accounts on any other PDS keep signing in with OAuth.

## Turning it on

It is on by default. When the feature registers, it adds `https://<hostname>` to `atp-appview.auth.frontend.password_hosts`, next to any hosts the app lists itself. To turn it off:

```dotenv
ATP_APPVIEW_HOSTING_PASSWORD_SIGN_IN=false
```

Nothing is added without `hosting.hostname` set.

## Where the session lives

The browser signs in at the PDS with `com.atproto.server.createSession`, so the password never reaches the app's server. atp-appview keeps the tokens in its account store as a legacy session, refreshes and ends it at the PDS directly, and starts the server session from a service auth token, as it does for OAuth. See [Auth](../getting-started/auth.md) for `signInWithPassword()` and `pdsFetch()`.

> [!NOTE]
> A password session is not bound to a key. Whoever reads the browser's storage can use it, and a session from the main password can manage the account: its email, its password and its identity. Bluesky's app works the same way.

## Managing the account

With that session the app's own pages manage the account at the PDS, through atp-appview's `pdsFetch()`:

| Action | How |
|---|---|
| Confirm the email | `requestEmailConfirmation`, then `confirmEmail` with the emailed code |
| Change the email | `requestEmailUpdate`, then `updateEmail` with the code sent to the current address when it is confirmed. A second code then goes to the new address. |
| Change the password | `requestPasswordReset` and `resetPassword`, which need no session |
| Delete the account | `requestAccountDelete`, then `deleteAccount` with the password and the emailed code |
| Email second factor | `updateEmail` with `emailAuthFactor` |
| Change the handle | `updateHandle` |

The hooks still run on these: [`ReservedHandles`](../pds/hooks.md#reservedhandles) on `updateHandle`, [`BlockDisposableEmail`](../pds/hooks.md#blockdisposableemail) on `updateEmail`, and the [account events](../pds/events.md#from-the-proxy) on `updateHandle` and `deleteAccount`.

Other apps still sign these accounts in through the PDS's own OAuth pages, with the same password.
