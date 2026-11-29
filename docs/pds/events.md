# Events

Events come from one of two sources, set by `hosting.events.source` (`ATP_APPVIEW_HOSTING_EVENTS`). Only one runs at a time, so no change fires twice. Both fire the same events and update `atp_host_accounts`.

| | `proxy` (default) | `firehose` |
|---|---|---|
| Runs | in the proxy, on each request | `appview:host:listen`, a long-running worker |
| Needs | nothing more | `socialdept/atp-signals`, which needs `ext-gmp` |
| Can refuse a write | yes, with `RecordWriting` | no, the write has happened |
| Sees changes made around the public hostname | no | yes |
| Replays past changes | no | yes, from what the PDS still keeps |
| `seq` on events | null | the firehose position |

## From the proxy

The `RecordEvents` and `AccountEvents` hooks see changes on their way to the PDS:

- **Record writes:** `createRecord`, `putRecord`, `deleteRecord` and `applyWrites`. Once the PDS has written a record, the record event fires with the URI and CID the PDS answered. For `putRecord` the PDS is asked first whether the record exists, to tell a create from an update.
- **Account changes people make themselves:** `activateAccount`, `deactivateAccount`, `deleteAccount` and `updateHandle`, once the PDS has accepted them.
- **Admin actions** through `Host::takedown()`, `restore()` and `delete()` fire the same account events.
- **Blobs** upload straight to the PDS. `BlobReferenced` still fires when a record that uses the blob is written.

It misses changes made around the public hostname: the PDS's own admin tools run on the server, a DID document changed on the PLC with the account's own key, repo imports. Those need the firehose.

### Refusing a write

Before each record write through the proxy, `RecordWriting` fires. A listener that calls `refuse()` stops the write, and the PDS never sees it:

```php
use SocialDept\AtpAppview\Hosting\Events\RecordWriting;

Event::listen(function (RecordWriting $write) {
    if ($write->collection === 'app.bsky.feed.post' && Spam::matches($write->record)) {
        $write->refuse('This post was not published.');
    }
});
```

| Property | What it is |
|---|---|
| `repo` | The repo the request names, a DID or a handle |
| `action` | `create`, `update` or `delete` |
| `collection` | The record's collection |
| `rkey` | The record key, null for a create that lets the PDS pick one |
| `record` | The record, null on a delete |

The PDS still checks that the caller may write to the repo, so a false repo can only cause a refusal.

## From the firehose

```dotenv
ATP_APPVIEW_HOSTING_EVENTS=firehose
```

```sh
composer require socialdept/atp-signals
php artisan appview:host:listen
```

`appview:host:listen` reads the PDS's own `com.atproto.sync.subscribeRepos` on localhost and fires an event for each change. Run it under a process manager, like a queue worker. Signatures and proofs are not checked, since it is the app's own PDS.

| Option | What it does |
|---|---|
| `--from-start` | Forget the saved position and read from the oldest event the PDS keeps |
| `--max-time=` | Stop after this many seconds, for supervisors that restart it |

- **Position.** The last position is saved in `atp_host_cursors`, in the same transaction as the batch's events. A listener that throws rolls both back, and the stream resumes from the saved position, so each event is delivered at least once. The first run replays everything the PDS still keeps.
- **The accounts table.** Every account the firehose reports gets a row in `atp_host_accounts`, linked to a user or not, with its handle, `active` and `status` kept current. A later [claim](../accounts/invites.md#claiming-accounts) fills in that row.
- **Deleted accounts.** The reference PDS drops a deleted account's commits from its firehose history, so a listener that was not running at the time cannot read them later.

`appview:host:listen` refuses to run while events come from the proxy. With events from the firehose, the two event hooks run on nothing, so record writes go straight to the PDS.
