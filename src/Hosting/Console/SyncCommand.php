<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;

class SyncCommand extends Command
{
    protected $signature = 'appview:host:sync';

    protected $description = 'Bring atp_host_accounts in step with the accounts on the PDS';

    public function handle(HostManager $host): int
    {
        $seen = [];
        $cursor = null;
        $added = $updated = 0;

        do {
            $page = $host->driver()->accounts($cursor, 500);

            foreach ($page->accounts as $account) {
                $seen[$account->did] = true;
                $row = HostedAccount::query()->firstOrNew(['did' => $account->did]);
                $row->forceFill(['handle' => $account->handle, 'active' => $account->active, 'status' => $account->status]);

                if (! $row->exists) {
                    $added++;
                } elseif ($row->isDirty()) {
                    $updated++;
                }

                $row->save();
            }

            $cursor = $page->cursor;
        } while ($page->hasMore());

        // Rows for accounts the PDS no longer has are kept, linked as they were, and marked deleted.
        $gone = HostedAccount::query()
            ->whereNotIn('did', array_keys($seen) ?: [''])
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'deleted'))
            ->update(['active' => false, 'status' => 'deleted', 'updated_at' => now()]);

        $this->components->info("Added {$added} accounts, updated {$updated}, marked {$gone} deleted.");

        return self::SUCCESS;
    }
}
