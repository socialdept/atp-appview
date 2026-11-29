# Signing up

A new account can be made on the PDS's own sign-up page or in the app's own form. In both cases, in `managed` and `invite-only` modes the PDS only takes a code the app gave out. The app runs its own checks before that, such as a captcha, an email check or rate limits.

## On the PDS's sign-up page

```php
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Facades\Host;

try {
    return Host::signUp()->for($user)->redirect();
} catch (SignUpRefused $e) {
    return back()->withErrors(['code' => $e->getMessage()]);
}
```

In `managed` mode, `redirect()` issues a single-use invite on the PDS, records it with the other [invite codes](../getting-started/invites.md), with its expiry, and sends the person to `https://<hostname>/account/sign-up?invite=CODE`. The [`PrefillSignupInvite` hook](../pds/hooks.md#prefillsignupinvite) fills the code field from the link.

| Method | What it does |
|---|---|
| `for($user)` | The app user the account will belong to. Optional, for apps that make users at first sign-in. |
| `withCode($code)` | The code the person brought. Needed in `invite-only` mode, accepted in `managed` mode. It is checked immediately: unknown, expired, disabled and used codes throw `SignUpRefused`. |
| `expiresIn($minutes)` | How long the issued invite lasts, instead of `hosting.sign_up.expires_after` (`ATP_APPVIEW_HOSTING_INVITE_EXPIRES_AFTER`, 30 minutes). |
| `invite()` | The `Invite` the sign-up uses, issued or brought, or null in `open` mode. |
| `url()` | The sign-up page's address, with the code. |
| `redirect()` | A redirect to that address. |

When the person comes back, usually by signing in with OAuth, link the account to them with [`Host::claim()`](invites.md#claiming-accounts). With the proxy in place, `InviteGating` has already claimed it at sign-up.

## From an OAuth sign-in

A sign-in started with `prompt=create`, such as atp-appview's sign-in with a provider set to `create: true`, opens the PDS's sign-up page through OAuth. The [`OAuthSignUpInvites` hook](../pds/hooks.md#oauthsignupinvites) issues the invite for it and `PrefillSignupInvite` fills it in, with no change to the sign-in.

## In the app's own form

To keep sign-up on the app's own pages, the browser makes the account at the PDS itself, with a code the app hands out. The app only needs an endpoint that issues the code:

```php
use SocialDept\AtpAppview\Hosting\Exceptions\SignUpRefused;
use SocialDept\AtpAppview\Facades\Host;

Route::post('/register/invite', function () {
    try {
        return ['code' => Host::signUp()->invite()?->code];
    } catch (SignUpRefused $e) {
        return response()->json(['message' => $e->getMessage()], 403);
    }
})->middleware(['guest', 'throttle:10,1']);
```

The browser then calls the PDS on its public hostname:

1. `com.atproto.server.createAccount` with the handle, email, password and `inviteCode`. The request goes through the proxy, so the [built-in hooks](../pds/hooks.md) check the handle, the email and the code first, and claim the account once the PDS has made it.
2. `com.atproto.server.createSession` to sign in, or atp-appview's `signInWithPassword()`. See [Password sign-in](password-sign-in.md).
3. `com.atproto.server.requestEmailConfirmation` with the new session, which emails a code, and `com.atproto.server.confirmEmail` with that code.

```js
const answer = await fetch(`https://${hostname}/xrpc/com.atproto.server.createAccount`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ handle, email, password, inviteCode: code }),
});

if (!answer.ok) {
    const { error, message } = await answer.json();   // such as HandleNotAvailable, "Reserved handle"
}
```

The proxy answers the browser's CORS preflight with the PDS's own answer, and every refusal from a hook can be read from the app's pages, so the form can show why a sign-up was refused.

Check `resolveHandle` on the PDS first to tell the person a handle is taken before they submit.

### Requiring a confirmed email

`Host::account($did)->emailConfirmedAt` is null until the account confirms its email with the PDS's code. An app that requires a confirmed address checks it there, for example when someone signs in after leaving sign-up before the code:

```php
$account = Host::account($did);

if ($account?->email && $account->emailConfirmedAt === null) {
    return redirect()->route('email.confirm');
}
```
