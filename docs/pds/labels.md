# Labels

Labelers are services that label accounts and records, such as Bluesky's own moderation service. The app follows the ones it trusts, and keeps their labels on its own PDS's accounts and records, so [rules](moderation-rules.md) and moderators can act on them.

## Following labelers

```sh
php artisan appview:host:labelers follow did:plc:ar7c4by46qjdydhdevvrndac
php artisan appview:host:labelers                 # list
php artisan appview:host:labelers unfollow did:plc:...
```

Following finds the labeler's endpoint from the `#atproto_labeler` service in its DID document, stores it in `atp_host_labelers`, and fetches the labels it already holds on the PDS's accounts. Unfollowing forgets the labeler and its labels. The same from code:

```php
Host::labels()->follow($did);
Host::labels()->unfollow($did);
Host::labels()->labelers();
```

## Live labels

```sh
composer require socialdept/atp-signals
php artisan appview:host:labels
```

`appview:host:labels` opens each followed labeler's `subscribeLabels` stream, saves each one's position with every batch, and checks every minute for labelers followed or unfollowed. A labeler followed now starts at its newest label. `--max-time=` stops it after so many seconds. Run it under a process manager.

## Backfill

```sh
php artisan appview:host:labels-backfill
php artisan appview:host:labels-backfill did:plc:...   # one labeler
```

It asks each labeler about every account on the PDS, and about their records with `at://<did>/*`. Some labelers refuse wildcard queries, Bluesky's among them. Those are asked about accounts alone, and their record labels only arrive through the stream.

## What is kept

- Only labels about an account in `atp_host_accounts`, or one of its records, are kept, in `atp_host_labels`.
- A label must name the labeler whose stream or answer carried it.
- For each labeler, subject and value, the newest label is kept. A negation or an expired label removes it.
- `LabelApplied` fires for a new label and `LabelRemoved` when one goes.

```php
Host::labels()->for($did);                                     // current labels on the account and its records
Host::labels()->count($did, ['spam', 'scam'], since: now()->subDay(), on: 'records');
```

`count()` counts a record with the same label from several labelers once. `on` is `records` (the default), `account` or `all`.

## Signatures

Labels are read over TLS from the endpoint the labeler's DID document names. To also check each label's signature against the labeler's `#atproto_label` key, and drop the ones that fail:

```dotenv
ATP_APPVIEW_HOSTING_VERIFY_LABEL_SIGNATURES=true
```

```sh
composer require socialdept/atp-cbor
```

The key is kept on the labeler's row and looked up again, at most every ten minutes, when a label fails. A label that fails is dropped and logged.
