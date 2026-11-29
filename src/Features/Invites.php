<?php

namespace SocialDept\AtpAppview\Features;

/**
 * Invites are part of auth since v0.5.0: their tables and commands always
 * load, and the gate is turned on with atp-appview.auth.invites.gate. This
 * feature is kept so a features list from v0.4.15 still loads, and adds
 * nothing. Remove it from atp-appview.features.
 *
 * @deprecated
 */
class Invites implements Feature
{
    public function requires(): array
    {
        return [];
    }

    public function register(AppView $appview): void
    {
    }
}
