<?php

namespace SocialDept\AtpAppview\Hosting\Data;

use SocialDept\AtpAppview\Hosting\Enums\Action;

/**
 * The actions a driver supports, so an application can hide the ones it does not.
 */
final readonly class Capabilities
{
    /** @var list<Action> */
    public array $actions;

    public function __construct(Action ...$actions)
    {
        $this->actions = array_values(array_unique($actions, SORT_REGULAR));
    }

    public static function all(): self
    {
        return new self(...Action::cases());
    }

    public function supports(Action $action): bool
    {
        return in_array($action, $this->actions, true);
    }
}
