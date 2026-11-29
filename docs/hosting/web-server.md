# The web server

The PDS listens on localhost, so a web server in front of it serves the public hostname and every handle under the handle domain, with TLS. It also sends some requests through the app first. The package prints that server's config from the hooks that are turned on.

```
Internet → web server (TLS for hostname and *.handle_domain)
  ├─ methods with a hook (createAccount, …) → the app ──→ PDS
  └─ everything else, the firehose included ────────────→ PDS
```

- **Only hooked methods go through PHP.** A PDS write takes a few milliseconds, and sending every request through PHP-FPM would add more than that. A slow blob upload would also hold a worker the app needs for its own pages.
- **The firehose goes straight to the PDS.** PHP cannot hold its websocket open.
- **Handle resolution** (`/.well-known/atproto-did` on each handle) goes to the PDS too.

## Caddy

```sh
php artisan appview:host:caddy
php artisan appview:host:caddy --app=127.0.0.1:8000
```

It prints a site for `hosting.hostname` and `*.handle_domain`. Paths a hook runs on are rewritten to `/<proxy.path>/...` and sent to the app at `--app`, by default `app.url`. Everything else goes to the PDS. The output passes `caddy validate`.

The wildcard needs a certificate of its own, from a DNS challenge or with on-demand TLS.

## nginx

```sh
php artisan appview:host:nginx \
    --certificate=/etc/ssl/example.social.pem \
    --certificate-key=/etc/ssl/example.social.key
```

| Option | Default |
|---|---|
| `--app` | `app.url`, where nginx reaches the app |
| `--listen` | `443 ssl`, the listen directive's address and options |
| `--certificate`, `--certificate-key` | the certificate for the hostname and the handle wildcard |

The site carries the websocket upgrade for the firehose, and passes `nginx -t`.

## When the hooks change

Turning a hook on or off, or adding one of the app's own, changes which paths go through the app. Print the site again and reload the web server.

> [!WARNING]
> Never expose the PDS's port directly. The PDS trusts the client address in `X-Forwarded-For`, which the web server overwrites, and a request that skips the web server also skips every hook.
