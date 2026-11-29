# Event reference

All events are in `SocialDept\AtpAppview\Hosting\Events`. `seq` is the firehose position, null for events from the proxy.

## Records

| Event | When | Carries |
|---|---|---|
| `RecordWriting` | before a write through the proxy | `repo`, `action`, `collection`, `rkey`, `record`, and `refuse($message)`. See [Refusing a write](events.md#refusing-a-write). |
| `RecordCreated` | a record is created | `did`, `collection`, `rkey`, `cid`, `record`, `rev`, `seq`, and `uri()` |
| `RecordUpdated` | a record is updated | the same |
| `RecordDeleted` | a record is deleted | the same, with `record` null |
| `BlobReferenced` | a created or updated record points at a blob, anywhere in it | `did`, `uri` (the record's), `cid` (the blob's), `mimeType`, `size`, `seq` |

Records from the firehose are decoded, with links as `['$link' => cid]`.

## Accounts

| Event | When | Carries |
|---|---|---|
| `AccountActivated` | an account becomes active | `did`, `active`, `status`, `seq` |
| `AccountDeactivated` | an account is deactivated, taken down, suspended or deleted | `did`, `active`, `status` (`deactivated`, `takendown`, `suspended` or `deleted`), `seq` |
| `HandleChanged` | an account's handle changes | `did`, `previous`, `handle`, `seq` |
| `AccountClaimed` | an account is linked to its app user | `account`, the `HostedAccount` |

## Labels and moderation

| Event | When | Carries |
|---|---|---|
| `LabelApplied` | a followed labeler puts a new label on an account or record | `label`, the `Label` model, and `onAccount()` |
| `LabelRemoved` | a labeler negates a label, or sends it already expired | the same |
| `ModerationActionTaken` | any [moderation action](moderation.md) | `event`, the `ModerationEvent` logged |
