<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use React\EventLoop\Loop;
use SocialDept\AtpAppview\Hosting\Labels\Labels;
use SocialDept\AtpAppview\Hosting\Models\Labeler;
use SocialDept\AtpSignals\Labels\LabelStream;
use Throwable;

class LabelsCommand extends Command
{
    protected $signature = 'appview:host:labels
        {--max-time=0 : Stop after this many seconds, 0 for never}';

    protected $description = 'Follow the labelers\' streams and keep their labels on the PDS\'s accounts';

    /** @var array<string, LabelStream> */
    private array $streams = [];

    public function handle(Labels $labels): int
    {
        if (! class_exists(LabelStream::class)) {
            $this->components->error('appview:host:labels needs socialdept/atp-signals ^2.3.3, which needs ext-gmp. Install it with composer require socialdept/atp-signals.');

            return self::FAILURE;
        }

        $this->sync($labels);

        if ($this->streams === []) {
            $this->components->warn('No labelers are followed yet. Follow one with appview:host:labelers follow <did>. Checking again every minute.');
        }

        // Labelers followed or unfollowed while this runs are picked up every minute.
        Loop::addPeriodicTimer(60, fn () => $this->sync($labels));

        $stop = function () {
            foreach ($this->streams as $stream) {
                $stream->close();
            }

            Loop::stop();
        };

        $this->trap([SIGINT, SIGTERM], $stop);

        if (($seconds = (int) $this->option('max-time')) > 0) {
            Loop::addTimer($seconds, $stop);
        }

        Loop::run();

        return self::SUCCESS;
    }

    private function sync(Labels $labels): void
    {
        $followed = $labels->labelers()->keyBy('did');

        foreach (array_diff_key($this->streams, $followed->all()) as $did => $stream) {
            $stream->close();
            unset($this->streams[$did]);
        }

        foreach ($followed as $did => $labeler) {
            if (isset($this->streams[$did])) {
                continue;
            }

            $stream = new LabelStream($labeler->endpoint);
            $stream
                ->onBatch(function (array $batch, ?int $seq) use ($labels, $did) {
                    // Labels and the new position commit together, so a failed batch comes again.
                    DB::connection(config('atp-appview.hosting.database.connection'))->transaction(function () use ($labels, $did, $batch, $seq) {
                        $labels->apply($did, $batch);

                        if ($seq !== null) {
                            Labeler::query()->whereKey($did)->update(['cursor' => $seq, 'updated_at' => now()]);
                        }
                    });
                })
                ->onError(fn (Throwable $e) => Log::warning("atp-appview hosting labels from {$did}: {$e->getMessage()}"));

            // A labeler followed just now starts at its newest label. appview:host:labelers follow fetched the older ones.
            $stream->open(fn () => Labeler::query()->whereKey($did)->value('cursor'));
            $this->streams[$did] = $stream;
            $this->components->info("Reading labels from {$did}.");
        }
    }
}
