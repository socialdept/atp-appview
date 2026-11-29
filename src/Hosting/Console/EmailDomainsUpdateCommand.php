<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use Throwable;

class EmailDomainsUpdateCommand extends Command
{
    protected $signature = 'appview:host:email-domains-update';

    protected $description = 'Download the newest list of disposable email domains';

    /** A list much shorter than this is a broken download, not the list. */
    private const MINIMUM = 1000;

    public function handle(Factory $http, Filesystem $files): int
    {
        $source = (string) config('atp-appview.hosting.proxy.disposable_email.source');
        $path = (string) config('atp-appview.hosting.proxy.disposable_email.path');

        try {
            $response = $http->timeout(30)->get($source);
        } catch (Throwable $e) {
            $this->components->error("The list could not be downloaded from {$source}: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($response->failed()) {
            $this->components->error("The list could not be downloaded from {$source}: {$response->status()}.");

            return self::FAILURE;
        }

        $domains = [];

        foreach (preg_split('/\R/', $response->body()) ?: [] as $line) {
            $line = strtolower(trim($line));

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/', $line) !== 1) {
                $this->components->error("The download is not a list of domains. It has \"{$line}\". The current list is kept.");

                return self::FAILURE;
            }

            $domains[$line] = true;
        }

        if (count($domains) < self::MINIMUM) {
            $this->components->error('The download has '.count($domains).' domains, fewer than '.self::MINIMUM.'. The current list is kept.');

            return self::FAILURE;
        }

        $previous = $files->exists($path) ? count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : null;

        // Written beside the list and moved over it, so a reader never sees half a file.
        $files->ensureDirectoryExists(dirname($path));
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $files->put($temporary, implode("\n", array_keys($domains))."\n");
        $files->move($temporary, $path);

        $this->components->info(sprintf(
            'Saved %d disposable email domains to %s%s.',
            count($domains),
            $path,
            $previous === null ? '' : ", {$previous} before",
        ));

        return self::SUCCESS;
    }
}
