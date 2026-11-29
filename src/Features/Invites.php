<?php

namespace SocialDept\AtpAppview\Features;

use LogicException;
use SocialDept\AtpAppview\Console\InvitesAdmitCommand;
use SocialDept\AtpAppview\Console\InvitesIssueCommand;
use SocialDept\AtpAppview\Features;
use SocialDept\AtpAppview\Invites\Invites as InvitesService;

/**
 * Invites: an invite gate for every Atmosphere account. With the gate on
 * (atp-appview.invites.gate), an account needs access to start a session
 * and to call the app as a viewer. It gets access by redeeming a code, from
 * an operator, or automatically, and accounts turned away wait on a list.
 * Adds atp_invites, atp_invite_uses and atp_access, and the
 * appview:invites:issue and appview:invites:admit commands.
 *
 * Off, or with the gate off, every account signs in as before.
 */
class Invites implements Feature
{
    public function requires(): array
    {
        return [];
    }

    public function register(AppView $appview): void
    {
        $appview
            ->config('invites')
            ->migrations(__DIR__.'/../../database/migrations/invites')
            ->commands([InvitesIssueCommand::class, InvitesAdmitCommand::class]);

        app()->singleton(InvitesService::class);
    }

    public static function on(): bool
    {
        return Features::enabled(self::class);
    }

    /**
     * @throws LogicException when the feature is off
     */
    public static function ensureOn(): void
    {
        if (! self::on()) {
            throw new LogicException('This needs the invites feature: add Features::invites() to atp-appview.features.');
        }
    }
}
