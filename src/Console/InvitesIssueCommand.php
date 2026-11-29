<?php

namespace SocialDept\AtpAppview\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Invites\Invites;

class InvitesIssueCommand extends Command
{
    protected $signature = 'appview:invites:issue
        {--count=1 : How many codes to make}
        {--uses=1 : How many accounts each code lets in}
        {--expires= : Minutes until each code expires. Leave out for never}
        {--for= : The one account DID each code is for}';

    protected $description = 'Make invite codes for the invite gate';

    public function handle(Invites $invites): int
    {
        $expires = $this->option('expires');

        foreach (range(1, max(1, (int) $this->option('count'))) as $ignored) {
            $this->line($invites->issue(
                uses: (int) $this->option('uses'),
                expiresIn: $expires === null ? null : (int) $expires,
                for: $this->option('for') ?: null,
            )->code);
        }

        return self::SUCCESS;
    }
}
