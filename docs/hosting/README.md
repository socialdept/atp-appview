# Hosting

The hosting feature lets the app host its own users' Atmosphere accounts on a PDS it runs. The PDS is Bluesky's reference PDS, which atp-appview runs and connects to the app:

- **The PDS:** `appview:host:serve` runs the reference PDS in Docker next to the app, writes its settings from the app's config and makes its keys on first start.
- **Sign-up:** four modes, from open to closed. In the default mode every sign-up gets a single-use invite from the app, so scripts that call the PDS directly cannot make accounts.
- **Request hooks:** the web server sends chosen XRPC methods through the app before they reach the PDS, so the app can refuse reserved handles, disposable email addresses and bad invite codes, or add rules of its own.
- **Password sign-in:** the PDS's accounts sign in to the app with their password, in the app's own form.
- **A host the operator runs:** the PDS is listed in `pds.hosts` with the `hosted` driver, so the package treats its accounts as hosted here and an identity's takedown reaches the PDS. See [Moderation](../trust/moderation.md).
- **Events:** record writes, account changes and handle changes become Laravel events, from the proxy or from the PDS's own firehose.
- **Labels and moderation:** follow labelers, and take down, restore, tag and note accounts, records and blobs, with every action logged and rules that act on events as code.
- **Drivers:** the local driver runs the PDS on the app's own server. When the app outgrows that, a managed host such as [Protobase](https://protobase.at) can run it instead, on the same hostname, with no identity changes.

## Turning it on

```php
// config/atp-appview.php
use SocialDept\AtpAppview\Features;

'features' => [
    Features::hosting(),
],
```

Its sign-up codes are [invite codes](../getting-started/invites.md), part of auth, so one code works for a sign-up on the PDS and a sign-in with any account. Its settings are in `config/atp-appview/hosting.php`, published with the rest of the config by `php artisan vendor:publish --tag=atp-appview-config`. Run `php artisan migrate` for its tables, and add `Features::schedule()` to `routes/console.php` for the invite cleanup and the disposable email list update. See [Features](../getting-started/features.md).

To run the PDS in some environments only, list the feature behind an env value of the app's own. Its tables, routes and commands then exist only where it is on:

```php
'features' => [
    ...(env('APP_HOSTING_ENABLED', false) ? [Features::hosting()] : []),
],
```

Code that works with or without hosting checks `Hosting::on()` before it reads the feature's tables, and `Hosting::serving()` before it asks the PDS for anything. `serving()` is true only when the feature is on and `hosting.hostname` is set, so the rest of the package, such as invite codes, never waits on a PDS that is not set up.

The local driver runs the PDS in Docker, so the server needs Docker too. Two optional packages add to it:

| Package | Needed for |
|---|---|
| `socialdept/atp-signals` (^2.3.3) | Events from the PDS's firehose (`appview:host:listen`) and live labels (`appview:host:labels`). Needs `ext-gmp`. |
| `socialdept/atp-cbor` (^0.2.3) | Checking label signatures (`hosting.labels.verify_signatures`). Needs `ext-gmp`. |

## Upgrading from v0.4

v0.5.0 moved the hosting feature's invites into the [invite codes](../getting-started/invites.md) that are part of auth. To upgrade:

1. Run `php artisan migrate`. It moves every code from `atp_host_invites` into `atp_invites`, turns each claim into a use, lets each claimed account in, points hosted accounts at the moved codes, and drops `atp_host_invites`.
2. A driver of your own implements `issueInvite(int $uses = 1, ?string $forAccount = null)`, so it can make codes with several uses and a holder.

`Host::signUp()`, `Host::invites()` and `Host::claim()` keep their signatures, and `Hosting\Models\Invite` still answers `did`, `claimed_at` and `isClaimed()`.

## Addresses

The feature works with three addresses:

| Setting | Example | What it is |
|---|---|---|
| `app.url` | `https://example.app` | The Laravel app. Never a handle domain. |
| `hosting.handle_domain` (`ATP_APPVIEW_HOSTING_HANDLE_DOMAIN`) | `example.social` | Where user handles live, as `alice.example.social`. |
| `hosting.hostname` (`ATP_APPVIEW_HOSTING_HOSTNAME`) | `pds.example.social` | The PDS's public hostname, the service endpoint in every account's DID document. |

```dotenv
ATP_APPVIEW_HOSTING_HOSTNAME=pds.example.social
ATP_APPVIEW_HOSTING_HANDLE_DOMAIN=example.social
```

> [!IMPORTANT]
> Keep user handles off the app's own domain. A search for the app's name on Bluesky should find the app's own account first, and user handles under it would push it down the results. Bluesky does the same with bsky.app and `*.bsky.social`.

Put the PDS hostname under the handle domain. Every DID document points at it, so keeping the hostname when the PDS moves to another server means no identity changes and no new sign-ins.

The other settings, each with its env variable:

| Setting | Env | Default |
|---|---|---|
| `hosting.driver` | `ATP_APPVIEW_HOSTING_DRIVER` | `local` |
| `hosting.sign_up.mode` | `ATP_APPVIEW_HOSTING_SIGN_UP` | `managed`. See [Sign-up modes](../accounts/sign-up-modes.md). |
| `hosting.password_sign_in` | `ATP_APPVIEW_HOSTING_PASSWORD_SIGN_IN` | `true`. See [Password sign-in](../accounts/password-sign-in.md). |
| `hosting.proxy.enabled` | `ATP_APPVIEW_HOSTING_PROXY` | `true` |
| `hosting.proxy.path` | `ATP_APPVIEW_HOSTING_PROXY_PATH` | `atp-appview/pds` |
| `hosting.events.source` | `ATP_APPVIEW_HOSTING_EVENTS` | `proxy`. See [Events](../pds/events.md). |
| `hosting.labels.verify_signatures` | `ATP_APPVIEW_HOSTING_VERIFY_LABEL_SIGNATURES` | `false` |
| `hosting.database.connection` | `ATP_APPVIEW_HOSTING_DB_CONNECTION` | the app's default connection |

The local driver's own settings, such as the port, the image and email, are in [Running the PDS](running-the-pds.md).

## Tables

| Table | Holds |
|---|---|
| `atp_invites`, `atp_invite_uses`, `atp_access` | The [invite codes](../getting-started/invites.md), part of auth, which hosting uses for its sign-ups |
| `atp_host_accounts` | Every account on the PDS the app knows of, with its handle, status and the app user it belongs to |
| `atp_host_cursors` | The firehose position for `appview:host:listen` |
| `atp_host_labelers`, `atp_host_labels` | Followed labelers and their labels on the PDS's accounts |
| `atp_host_moderation_events` | The moderation log |

## A first look

```sh
php artisan appview:host:serve --detach
php artisan appview:host:caddy
```

Send someone to the PDS's sign-up page with an invite issued for them, and link the account to them when they come back:

```php
use SocialDept\AtpAppview\Facades\Host;

return Host::signUp()->for($user)->redirect();

Host::claim($did, $user);
```

Look up and act on the accounts on the PDS:

```php
$account = Host::account('did:plc:...');

$account->handle;
$account->emailConfirmedAt;

Host::moderation()->account($account->did)->because('Spam reports')->takedown();
```

## Pages

- **[Running the PDS](running-the-pds.md)**: Starting the reference PDS, its secrets and data, and its settings.
- **[The web server](web-server.md)**: Caddy or nginx in front of the PDS, and which requests go through the app.
- **[Drivers](drivers.md)**: The driver contract, adding a driver, and moving the PDS to a managed host when you outgrow your own server.

Its accounts are covered under [Hosted accounts](../accounts/README.md), and its request hooks, events, labels and moderation under [PDS hooks and events](../pds/README.md).
