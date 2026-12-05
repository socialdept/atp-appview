<?php

namespace SocialDept\AtpAppview\Blocklist;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use SocialDept\AtpAppview\Index\Reconciler;
use Throwable;

/**
 * Reads the records a removed rule kept out from each repo's PDS, with
 * Jetstream as the source, where no Tap backfills them. A repo whose PDS
 * cannot be read is logged and skipped, so one bad host does not hold up the
 * rest.
 */
class ReconcileUnblocked implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 900;

    /**
     * @param  array<int, string>  $dids
     * @param  array<int, string>  $collections
     */
    public function __construct(
        public readonly array $dids,
        public readonly array $collections,
    ) {
    }

    public function handle(Reconciler $reconciler): void
    {
        foreach ($this->dids as $did) {
            try {
                $reconciler->reconcile($did, collections: $this->collections);
            } catch (Throwable $e) {
                Log::warning('[atp-appview] Could not read an unblocked repo from its PDS', ['did' => $did, 'error' => $e->getMessage()]);
            }
        }
    }
}
