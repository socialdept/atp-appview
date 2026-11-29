# Running the PDS

The local driver runs Bluesky's reference PDS (`ghcr.io/bluesky-social/pds`) as a Docker container on the same server as the app. It idles at about 240 MB, so it fits on a small server next to PHP-FPM, a queue worker and a database.

## Starting and stopping

```sh
php artisan appview:host:serve            # in the foreground, stopped with Ctrl+C
php artisan appview:host:serve --detach   # in the background, restarted by Docker until appview:host:stop
php artisan appview:host:stop
```

In the foreground it fits a process manager: an entry in `solo.yml` locally, a supervisor program in production. `--detach` hands the restarts to Docker instead.

Each start writes the PDS's settings from `config/atp-appview/hosting.php`, so a config change takes effect on the next `appview:host:serve`.

The PDS listens only on `127.0.0.1`, at `hosting.local.port` (`ATP_APPVIEW_HOSTING_LOCAL_PORT`, 2583). The web server in front of it serves the public hostname. See [The web server](web-server.md).

## Secrets and data

The first start makes the PDS's secrets (its JWT secret, admin password and PLC rotation key) and saves them at `hosting.local.keys_path`, by default `storage/app/atp-appview/hosting/keys.json`, readable only by its owner.

> [!CAUTION]
> Back up the secrets file. The rotation key controls every account's identity, and losing it loses the accounts.

The PDS keeps its accounts, repos and blobs under `hosting.local.data_path`, by default `storage/app/atp-appview/pds`. Back that up too.

A PDS set up before the hosting feature keeps its admin password with `hosting.local.admin_password` (`ATP_APPVIEW_HOSTING_LOCAL_ADMIN_PASSWORD`).

## Settings

| Setting | Env | Default |
|---|---|---|
| `hosting.local.port` | `ATP_APPVIEW_HOSTING_LOCAL_PORT` | `2583` |
| `hosting.local.url` | `ATP_APPVIEW_HOSTING_LOCAL_URL` | `http://127.0.0.1:<port>`, where the app reaches the PDS |
| `hosting.local.image` | `ATP_APPVIEW_HOSTING_LOCAL_IMAGE` | a pinned release of `ghcr.io/bluesky-social/pds` |
| `hosting.local.container` | `ATP_APPVIEW_HOSTING_LOCAL_CONTAINER` | `atp-appview-pds` |
| `hosting.local.data_path` | `ATP_APPVIEW_HOSTING_LOCAL_DATA_PATH` | `storage/app/atp-appview/pds` |
| `hosting.local.keys_path` | `ATP_APPVIEW_HOSTING_LOCAL_KEYS_PATH` | `storage/app/atp-appview/hosting/keys.json` |
| `hosting.local.plc_url` | `ATP_APPVIEW_HOSTING_LOCAL_PLC_URL` | `https://plc.directory` |
| `hosting.local.crawlers` | `ATP_APPVIEW_HOSTING_LOCAL_CRAWLERS` | `https://bsky.network`, the relays asked to crawl the PDS, comma separated |
| `hosting.local.appview.url`, `hosting.local.appview.did` | `ATP_APPVIEW_HOSTING_LOCAL_APPVIEW_URL`, `ATP_APPVIEW_HOSTING_LOCAL_APPVIEW_DID` | Bluesky's AppView |
| `hosting.local.email.smtp_url` | `ATP_APPVIEW_HOSTING_LOCAL_SMTP_URL` | none, such as `smtp://user:pass@smtp.example.com:587` |
| `hosting.local.email.from` | `ATP_APPVIEW_HOSTING_LOCAL_EMAIL_FROM` | `noreply@<handle domain>` |
| `hosting.local.dev_mode` | `ATP_APPVIEW_HOSTING_LOCAL_DEV_MODE` | `false` |
| `hosting.local.timeout` | `ATP_APPVIEW_HOSTING_LOCAL_TIMEOUT` | `10` seconds for admin calls |
| `hosting.local.environment` | | more environment variables for the PDS, passed as they are |

The PDS sends verification, sign-in and reset codes by email, so set the SMTP URL before anyone signs up.

`dev_mode` lets the PDS run over plain HTTP and trust private addresses. Use it for local development only, against a local PLC.

## Keeping the accounts table current

`atp_host_accounts` lists the accounts on the PDS the app knows of. Sign-ups and [events](../pds/events.md) keep it current. To rebuild it from the PDS's own account list:

```sh
php artisan appview:host:sync
```

Rows for accounts the PDS no longer has are marked deleted, and keep their link to the user.
