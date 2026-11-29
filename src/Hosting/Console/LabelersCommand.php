<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Labels\Labels;

class LabelersCommand extends Command
{
    protected $signature = 'appview:host:labelers
        {action=list : list, follow or unfollow}
        {did? : The labeler\'s DID, for follow and unfollow}';

    protected $description = 'List, follow or unfollow the labelers whose labels on the PDS\'s accounts count';

    public function handle(Labels $labels): int
    {
        $action = (string) $this->argument('action');
        $did = (string) $this->argument('did');

        if (in_array($action, ['follow', 'unfollow'], true) && $did === '') {
            $this->components->error("{$action} needs the labeler's DID.");

            return self::FAILURE;
        }

        try {
            match ($action) {
                'follow' => $this->follow($labels, $did),
                'unfollow' => $this->unfollow($labels, $did),
                'list' => $this->list($labels),
                default => throw new HostException("The action is list, follow or unfollow, not \"{$action}\"."),
            };
        } catch (HostException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function follow(Labels $labels, string $did): void
    {
        $labeler = $labels->follow($did);
        $result = $labels->backfill($did);

        $this->components->info("Following {$did} at {$labeler->endpoint}. It holds {$result['applied']} labels on this PDS's accounts and records.");
    }

    private function unfollow(Labels $labels, string $did): void
    {
        $labels->unfollow($did);
        $this->components->info("Stopped following {$did}, and forgot its labels.");
    }

    private function list(Labels $labels): void
    {
        $labelers = $labels->labelers();

        if ($labelers->isEmpty()) {
            $this->components->info('No labelers are followed. Follow one with appview:host:labelers follow <did>.');

            return;
        }

        $this->table(['Labeler', 'Endpoint', 'Stream position'], $labelers->map(fn ($l) => [$l->did, $l->endpoint, $l->cursor ?? 'not read yet'])->all());
    }
}
