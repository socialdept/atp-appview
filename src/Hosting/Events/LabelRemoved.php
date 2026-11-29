<?php

namespace SocialDept\AtpAppview\Hosting\Events;

use SocialDept\AtpAppview\Hosting\Models\Label;

/**
 * A followed labeler took a label off one of the PDS's accounts or records.
 */
class LabelRemoved
{
    public function __construct(
        public readonly Label $label,
    ) {
    }

    public function onAccount(): bool
    {
        return $this->label->isOnAccount();
    }
}
