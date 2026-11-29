<?php

namespace SocialDept\AtpAppview\Hosting\Moderation\Rules;

use SocialDept\AtpAppview\Hosting\Events\LabelApplied;
use SocialDept\AtpAppview\Hosting\Moderation\Rule;

/**
 * Acts when a followed labeler puts a label on an account, or on a record.
 * Configured in atp-appview.hosting.moderation.labels:
 *
 *     ['on' => 'account', 'values' => ['!takedown'], 'labelers' => ['did:plc:...'], 'action' => 'takedown'],
 *     ['on' => 'account', 'values' => ['spam', 'scam'], 'action' => 'tag:review'],
 *     ['on' => 'record', 'values' => ['!takedown'], 'action' => 'takedown'],
 *
 * Leave labelers out to take every followed labeler's word.
 */
class ActOnLabels extends Rule
{
    public function events(): array
    {
        return [LabelApplied::class];
    }

    public function handle(object $event): void
    {
        /** @var LabelApplied $event */
        $label = $event->label;
        $on = $event->onAccount() ? 'account' : 'record';

        foreach ((array) config('atp-appview.hosting.moderation.labels', []) as $entry) {
            if (($entry['on'] ?? 'account') !== $on
                || ! in_array($label->val, (array) ($entry['values'] ?? []), true)
                || (isset($entry['labelers']) && ! in_array($label->src, (array) $entry['labelers'], true))) {
                continue;
            }

            $subject = $on === 'account' ? $this->account($label->did) : $this->record($label->uri, $label->cid);

            $this->act($subject->with(['label' => $label->val, 'labeler' => $label->src]), (string) ($entry['action'] ?? 'note'), "Labeled {$label->val} by {$label->src}");
        }
    }
}
