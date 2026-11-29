# Moderation rules

A rule is moderation as code: a class that listens for the events it names and acts on what it sees. Rules run as event listeners, so they work on events from the proxy, the firehose and the labelers alike. Every action a rule takes is logged with the rule as its cause.

```php
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Moderation\Rule;

class TakeDownScamLinks extends Rule
{
    public function events(): array
    {
        return [RecordCreated::class];
    }

    public function handle(object $event): void
    {
        if (ScamLinks::in($event->record)) {
            $this->record($event->uri(), $event->cid)->because('Scam link')->takedown();
        }
    }
}
```

List it in `hosting.moderation.rules`:

```php
// config/atp-appview/hosting.php
'moderation' => [
    'rules' => [
        SocialDept\AtpAppview\Hosting\Moderation\Rules\ActOnLabels::class,
        SocialDept\AtpAppview\Hosting\Moderation\Rules\CountRecordLabels::class,
        App\Moderation\TakeDownScamLinks::class,
    ],
],
```

Inside a rule, `$this->account($did)`, `$this->record($uri, $cid)` and `$this->blob($did, $cid)` give the same subjects as [`Host::moderation()`](moderation.md), with the rule already set as the cause. A rule is built fresh from the container for each event.

## Built-in rules

Both do nothing until configured. Their actions are `note`, `takedown` or `tag:<name>`. A takedown already taken is not taken again, and a tag already on the subject is not added again.

### ActOnLabels

Acts when a [label](labels.md) lands on an account or a record, optionally only from certain labelers:

```php
'moderation' => [
    'labels' => [
        ['on' => 'account', 'values' => ['!takedown'], 'labelers' => ['did:plc:...'], 'action' => 'takedown'],
        ['on' => 'account', 'values' => ['spam'], 'action' => 'tag:review'],
        ['on' => 'record', 'values' => ['!takedown'], 'action' => 'takedown'],
    ],
],
```

| Key | What it is |
|---|---|
| `on` | `account` or `record`, by default `account` |
| `values` | The label values to act on |
| `labelers` | Only labels from these labelers' DIDs. Leave it out for any followed labeler. |
| `action` | What to do, by default `note` |

### CountRecordLabels

Acts on an account once enough of its records carry certain labels within a window:

```php
'moderation' => [
    'record_counts' => [
        ['values' => ['spam', 'scam'], 'count' => 3, 'within' => 1440, 'action' => 'tag:review'],
        ['values' => ['spam', 'scam'], 'count' => 5, 'within' => 1440, 'action' => 'takedown'],
    ],
],
```

`within` is in minutes. A record with the same label from several labelers is counted once. Each entry acts on an account at most once per window.
