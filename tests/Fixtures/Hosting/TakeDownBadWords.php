<?php

namespace SocialDept\AtpAppview\Tests\Fixtures\Hosting;

use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Moderation\Rule;

class TakeDownBadWords extends Rule
{
    public function events(): array
    {
        return [RecordCreated::class];
    }

    public function handle(object $event): void
    {
        if (str_contains((string) ($event->record['text'] ?? ''), 'scam link')) {
            $this->record($event->uri(), $event->cid)->because('Scam link')->takedown();
        }
    }
}
