<?php

namespace SocialDept\AtpAppview\Hosting\Events;

use SocialDept\AtpAppview\Hosting\Models\ModerationEvent;

/**
 * A moderation action was taken and logged, by a person, a rule or the system.
 */
class ModerationActionTaken
{
    public function __construct(
        public readonly ModerationEvent $event,
    ) {
    }
}
