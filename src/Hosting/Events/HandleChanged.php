<?php

namespace SocialDept\AtpAppview\Hosting\Events;

/**
 * An account on the PDS now has a different handle.
 */
class HandleChanged
{
    public function __construct(
        public readonly string $did,
        public readonly ?string $previous,
        public readonly ?string $handle,
        public readonly ?int $seq,
    ) {
    }
}
