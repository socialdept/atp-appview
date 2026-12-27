<?php

namespace SocialDept\AtpAppview\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use SocialDept\AtpAppview\Ingest\Cursors;
use SocialDept\AtpAppview\Ingest\DeployedConfig;
use SocialDept\AtpAppview\Ingest\Heartbeats;
use SocialDept\AtpAppview\Ingest\Jetstream\JetstreamSource;
use SocialDept\AtpSignals\Jetstream\ClassicJetstreamStream;
use SocialDept\AtpSignals\Jetstream\JetstreamStream;

class JetstreamCommand extends Command
{
    protected $signature = 'appview:jetstream
                            {--from-live : Forget the saved cursor and start at the live tip}
                            {--url= : Follow this Jetstream instance instead of atp-appview.ingest.jetstream.url, needs --name}
                            {--name= : Name of this stream, which keeps its cursor and heartbeat apart from the main stream}
                            {--classic : The instance runs classic (v1) Jetstream, needs --name}
                            {--max-time=0 : Seconds to run before exiting, 0 for no limit}
                            {--max-batches=0 : Batches to handle before exiting, 0 for no limit}
                            {--memory=128 : Megabytes of memory to allow before exiting, 0 for no limit}';

    protected $description = 'Follow Jetstream v2 for records, identities and account status, in place of Tap';

    public function handle(Cache $cache, Cursors $cursors): int
    {
        if (! class_exists(JetstreamStream::class)) {
            $this->components->error('Jetstream needs socialdept/atp-signals: composer require socialdept/atp-signals (it needs ext-gmp).');

            return self::FAILURE;
        }

        $url = $this->option('url');
        $name = $this->option('name');

        if (((is_string($url) && $url !== '') || $this->option('classic')) && ! (is_string($name) && $name !== '')) {
            $this->components->error('--url and --classic need --name, so the stream keeps a cursor of its own.');

            return self::FAILURE;
        }

        if ($this->option('classic') && ! class_exists(ClassicJetstreamStream::class)) {
            $this->components->error('--classic needs socialdept/atp-signals with ClassicJetstreamStream: composer update socialdept/atp-signals');

            return self::FAILURE;
        }

        $source = $this->laravel->make(JetstreamSource::class);

        if (is_string($name) && $name !== '') {
            $source->following(is_string($url) && $url !== '' ? $url : $source->url(), $name, (bool) $this->option('classic'));
        }

        if ($this->option('from-live')) {
            $cursors->forget($source->cursorName());
        }

        $cursor = $cursors->get($source->cursorName());

        $this->components->info('Following '.$source->url().' from '.($cursor === null ? 'the live tip' : "seq {$cursor}").'. Press Ctrl+C to stop.');

        $source
            ->withLimits((int) $this->option('max-time'), (int) $this->option('max-batches'), (int) $this->option('memory'))
            ->withRestartSignal($cache)
            ->withHeartbeat($this->laravel->make(Heartbeats::class))
            ->withConfigWatch(fn () => DeployedConfig::signature(), DeployedConfig::signature())
            ->run();

        if ($source->stopReason() !== null) {
            $this->components->info("Stopped: {$source->stopReason()}.");
        }

        return self::SUCCESS;
    }
}
