<?php

namespace SocialDept\AtpAppview\Hosting\Moderation\Rules;

use SocialDept\AtpAppview\Hosting\Events\LabelApplied;
use SocialDept\AtpAppview\Hosting\Labels\Labels;
use SocialDept\AtpAppview\Hosting\Moderation\Rule;

/**
 * Acts on an account once enough of its records carry certain labels within
 * a window. Configured in atp-appview.hosting.moderation.record_counts:
 *
 *     ['values' => ['spam', 'scam'], 'count' => 3, 'within' => 1440, 'action' => 'tag:review'],
 *     ['values' => ['spam', 'scam'], 'count' => 10, 'within' => 1440, 'action' => 'takedown'],
 *
 * `within` is in minutes. Each record counts once per value, whichever
 * labelers put it there. An entry acts once per window for each account.
 */
class CountRecordLabels extends Rule
{
    public function __construct(
        private readonly Labels $labels,
    ) {
    }

    public function events(): array
    {
        return [LabelApplied::class];
    }

    public function handle(object $event): void
    {
        /** @var LabelApplied $event */
        if ($event->onAccount()) {
            return;
        }

        $did = $event->label->did;

        foreach ((array) config('atp-appview.hosting.moderation.record_counts', []) as $entry) {
            $values = (array) ($entry['values'] ?? []);
            $needed = max(1, (int) ($entry['count'] ?? 1));
            $since = now()->subMinutes(max(1, (int) ($entry['within'] ?? 1440)));
            $action = (string) ($entry['action'] ?? 'note');

            if (! in_array($event->label->val, $values, true)) {
                continue;
            }

            $count = $this->labels->count($did, $values, $since);

            if ($count < $needed) {
                continue;
            }

            $subject = $this->account($did)->with(['values' => $values, 'count' => $count]);
            $tag = str_starts_with($action, 'tag:') ? substr($action, 4) : null;

            if ($subject->already($tag ? 'tag' : $action, $since, $tag)) {
                continue;
            }

            $this->act($subject, $action, "{$count} records labeled ".implode(' or ', $values).' within '.$this->window((int) ($entry['within'] ?? 1440)));
        }
    }

    private function window(int $minutes): string
    {
        return match (true) {
            $minutes % 1440 === 0 => ($minutes / 1440).' '.($minutes === 1440 ? 'day' : 'days'),
            $minutes % 60 === 0 => ($minutes / 60).' '.($minutes === 60 ? 'hour' : 'hours'),
            default => "{$minutes} minutes",
        };
    }
}
