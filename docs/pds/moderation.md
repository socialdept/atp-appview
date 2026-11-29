# Moderation on the PDS

```php
use SocialDept\AtpAppview\Facades\Host;

Host::moderation()->account($did)->by($moderator)->because('Spam reports')->takedown();
Host::moderation()->record($uri)->tag('review');
Host::moderation()->blob($did, $cid)->takedown();
```

Each action is taken on a subject:

| Subject | What it is |
|---|---|
| `account($did)` | An account on the PDS |
| `record($uri, $cid = null)` | A record, by its AT-URI |
| `blob($did, $cid)` | A blob in an account's repo |

And described before it is taken:

| Method | What it adds to the log |
|---|---|
| `by($causer)` | Who took it: a user model, or a class name such as a rule's |
| `because($reason)` | Why. Also sent to the PDS as the takedown's reference, up to 120 characters. |
| `with($meta)` | Any more detail, as an array |

## The actions

| Action | Accounts | Records and blobs | Changes the PDS |
|---|---|---|---|
| `takedown()` | yes | yes | yes, the subject stops being served |
| `restore()` | yes | yes | yes, it is served again |
| `delete()` | yes | no, take them down instead | yes, the account is gone |
| `tag($tag)`, `untag($tag)` | yes | yes | no, a private marker in the app |
| `note($note)` | yes | yes | no |
| `denyInvites()`, `allowInvites()` | yes | no | no, whether the account earns and holds [invite codes](../getting-started/invites.md#the-invite-tree) |

`tags()` lists a subject's current tags, and `already($action, since: $time)` says whether an action was already taken on it.

A record takedown names one version of the record: the CID given, the one the log used last, or the current one from the PDS. A taken-down record is hidden from `getRecord`, so its restore uses the CID from the log.

Not every driver can do every action. `Host::capabilities()->supports(Action::TakedownRecord)` says whether it can, and calling one it cannot throws `UnsupportedAction`. See [Drivers](../hosting/drivers.md).

## The log

Every action writes a row to `atp_host_moderation_events`, with its subject, account, action, tag, reason, cause and meta, and fires `ModerationActionTaken` with that row.

```php
Host::moderation()->history($did);                    // the account, its records and blobs, newest first
Host::moderation()->record($uri)->history();          // one subject
```

> [!NOTE]
> `Host::takedown()`, `Host::restore()` and `Host::delete()` act on the PDS directly and are not logged. `Host::moderation()` is the logged path.
