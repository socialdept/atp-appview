<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use React\EventLoop\Loop;
use SocialDept\AtpAppview\Hosting\Changes;
use SocialDept\AtpAppview\Hosting\Firehose\Cursor;
use SocialDept\AtpAppview\Hosting\Firehose\RepoStream;
use SocialDept\AtpAppview\Hosting\Support\EventSource;
use SocialDept\AtpSignals\Streams\Stream;
use Throwable;

class ListenCommand extends Command
{
    protected $signature = 'appview:host:listen
        {--from-start : Forget the saved position and read the PDS\'s firehose from its oldest event}
        {--max-time=0 : Stop after this many seconds, 0 for never}';

    protected $description = 'Read the PDS\'s firehose and fire an event for each change';

    public function handle(Changes $events, Cursor $cursor): int
    {
        if (! class_exists(Stream::class)) {
            $this->components->error('appview:host:listen needs socialdept/atp-signals ^2.3.3, which needs ext-gmp. Install it with composer require socialdept/atp-signals.');

            return self::FAILURE;
        }

        if (EventSource::proxy()) {
            $this->components->error('Events come from the proxy (atp-appview.hosting.events.source). Set ATP_APPVIEW_HOSTING_EVENTS=firehose to read them from the firehose, so no change fires twice.');

            return self::FAILURE;
        }

        if ($this->option('from-start')) {
            $cursor->forget();
        }

        $stream = new RepoStream((string) config('atp-appview.hosting.local.url'));

        $stream
            ->onBatch(function (array $items, ?int $seq) use ($events, $cursor) {
                // The events and the new position commit together. A listener that throws
                // rolls both back, and the stream reconnects from the saved position.
                DB::connection(config('atp-appview.hosting.database.connection'))->transaction(function () use ($items, $seq, $events, $cursor) {
                    $events->handle($items);

                    if ($seq !== null) {
                        $cursor->set($seq);
                    }
                });
            })
            ->onInfo(fn (string $name, ?string $message) => $this->components->warn("The PDS sent {$name}: {$message}"))
            ->onError(function (Throwable $e) {
                Log::warning('atp-appview hosting firehose: '.$e->getMessage());
                $this->components->error($e->getMessage());
            });

        $this->trap([SIGINT, SIGTERM], fn () => $stream->stop());

        if (($seconds = (int) $this->option('max-time')) > 0) {
            Loop::addTimer($seconds, fn () => $stream->stop());
        }

        $this->components->info('Reading the PDS firehose from '.(($seq = $cursor->get()) ? "seq {$seq}" : 'its oldest event').'.');

        // 0 replays everything the PDS keeps. The saved position is read again on every reconnect.
        $stream->start(fn () => $cursor->get() ?? 0);

        return self::SUCCESS;
    }
}
