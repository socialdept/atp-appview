# Built-in hooks

The hooks in `hosting.proxy.hooks` run in the order listed, and the first one to answer in place of the PDS ends the chain. The defaults:

| Hook | Runs on | What it does |
|---|---|---|
| `ReservedHandles` | `createAccount`, `updateHandle`, the sign-up page's handle check | Refuses the app's own reserved names |
| `BlockDisposableEmail` | `createAccount`, `updateEmail` | Refuses throwaway email addresses |
| `InviteGating` | `createAccount` | Applies the sign-up mode, and claims new accounts |
| `OAuthSignUpInvites` | `oauth/par`, in `managed` mode | Issues an invite for an OAuth sign-up |
| `PrefillSignupInvite` | `account/sign-up`, `oauth/authorize` | Fills the invite code into the PDS's sign-up form |
| `RecordAccountInviteCodes` | `getAccountInviteCodes` | Records codes the PDS lists that the app does not have |
| `RecordEvents` | `createRecord`, `putRecord`, `deleteRecord`, `applyWrites` | Fires the record events. See [Sources](events.md#from-the-proxy). |
| `AccountEvents` | `activateAccount`, `deactivateAccount`, `deleteAccount`, `updateHandle` | Fires the account events |

Remove a hook from the list to turn it off. The two event hooks run on nothing while events come from the firehose.

The sign-up hooks also cover the PDS's own sign-up pages: `/account/sign-up`, and an OAuth sign-in started with `prompt=create`. Those post to the PDS's own sign-up API instead of `createAccount`, with the same handle, email and code, and expect errors in OAuth's shape (`{error, error_description}`). The hooks reply in the format each caller expects.

## ReservedHandles

Refuses names under the handle domain that the app keeps for itself, such as its own name, with the PDS's own error: `HandleNotAvailable`, "Reserved handle".

```php
// config/atp-appview/hosting.php
'proxy' => [
    'reserved_handles' => ['example', 'help'],
],
```

The reference PDS already reserves about a thousand common names (admin, support, www and the like), so the list is for names only this app cares about.

## BlockDisposableEmail

Refuses addresses on disposable email services at sign-up and on `updateEmail`, with the reference PDS's own wording: "This email address is not supported, please use a different email." Subdomains of a listed domain are refused too.

The list is the CC0 [disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains) blocklist. A copy ships with atp-appview, and `appview:host:email-domains-update` downloads the newest one into `hosting.proxy.disposable_email.path`. `Features::schedule()` runs it weekly, so a fresh list needs no release. A download that is not a list of domains, or has fewer than 1,000, is refused and the current list kept.

| Setting | Env | Default |
|---|---|---|
| `hosting.proxy.disposable_email.update` | `ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_UPDATE` | `weekly`, any Laravel schedule frequency, or null to turn it off |
| `hosting.proxy.disposable_email.source` | `ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_SOURCE` | the list on GitHub |
| `hosting.proxy.disposable_email.path` | `ATP_APPVIEW_HOSTING_DISPOSABLE_EMAIL_PATH` | `storage/app/atp-appview/hosting/disposable_email_domains.txt` |
| `hosting.proxy.disposable_email.block` | | more domains to refuse |
| `hosting.proxy.disposable_email.allow` | | listed domains to accept anyway |

## InviteGating

Applies the [sign-up mode](../accounts/sign-up-modes.md) on `createAccount` before the PDS sees it. `closed` refuses every sign-up. `managed` and `invite-only` need a code the app issued, unexpired and unused. A refusal is `InvalidInviteCode` with the reason, such as "The invite code has expired."

Once the PDS has made the account, it is [claimed](../accounts/invites.md#claiming-accounts) for the user its invite was issued for. A refused claim is logged, and the account is not removed.

## OAuthSignUpInvites

In `managed` mode, when one of the app's own OAuth clients starts a sign-in with `prompt=create`, it issues a single-use invite for that request. Only the app can sign a request as its own client, so the code still only reaches people who started at the app.

The app's clients are `hosting.sign_up.oauth_clients`: `ATP_CLIENT_ID`, plus any listed in `ATP_APPVIEW_HOSTING_OAUTH_CLIENTS`, comma separated.

## PrefillSignupInvite

Adds a small script to the PDS's sign-up page, and to an OAuth authorize page, that fills the code field when it appears. The code comes from the link's `invite=` or from `OAuthSignUpInvites`. The page only runs scripts from its own host, so the script is served on the PDS hostname at `/@atp-appview/signup-invite.js`, routed to the app.

## RecordAccountInviteCodes

When an account lists its invite codes at the PDS, records any the app does not have yet, such as an operator's made with `pdsadmin`, so they are checked like the app's own. The answer passes through unchanged. See [Invites](../getting-started/invites.md#codes-with-the-hosting-feature).

An app with a published `config/atp-appview/hosting.php` from before v0.5.1 adds it to `hosting.proxy.hooks` itself.

## How the proxy forwards

- Each matching hook's `before()` runs in order, and the first answer is sent in place of the PDS's.
- Otherwise the request goes to the PDS with its raw query string, cookies and headers, and `X-Forwarded-For` from the app's own client IP. Redirects are not followed. Then every `after()` runs.
- A browser's CORS preflight (`OPTIONS`) skips the hooks and gets the PDS's own answer. Every answer, a hook's refusal included, carries `Access-Control-Allow-Origin: *` when it has none, so a form on the app's own pages can read it.
- The proxy routes take no session, cookie encryption or CSRF middleware, so the PDS's own cookies pass through untouched.
- An unreachable PDS is a 502 `UpstreamFailure`. `hosting.proxy.timeout` (`ATP_APPVIEW_HOSTING_PROXY_TIMEOUT`, 30 seconds) caps each forwarded request.
- `hosting.proxy.enabled` (`ATP_APPVIEW_HOSTING_PROXY`) turns the routes off.
