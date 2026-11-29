<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Proxy\Hooks;
use SocialDept\AtpAppview\Hosting\Proxy\Routing;

class CaddyCommand extends Command
{
    protected $signature = 'appview:host:caddy
        {--app= : Where Caddy reaches this application, such as 127.0.0.1:8000. Defaults to app.url}';

    protected $description = 'Print the Caddy site that puts the PDS and its hooks on the public hostname';

    public function handle(Hooks $hooks): int
    {
        try {
            $routing = Routing::from($hooks, $this->option('app'));
        } catch (HostException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        ['hostname' => $hostname, 'handleDomain' => $handleDomain, 'app' => $app, 'appHost' => $appHost, 'pds' => $pds, 'prefix' => $prefix, 'paths' => $paths] = get_object_vars($routing);

        $matcher = implode(' ', $paths);

        $this->line(<<<CADDY
# The PDS for atp-appview's hosting feature. Requests with hooks go through the application, the
# rest, the firehose included, go straight to the PDS on {$pds}.
# Handles under {$handleDomain} resolve through the PDS's /.well-known/atproto-did,
# so the wildcard needs a certificate: a DNS challenge, or on-demand TLS.
{$hostname}, *.{$handleDomain} {
	encode zstd gzip

	@hooked path {$matcher}

	handle @hooked {
		rewrite * {$prefix}{uri}
		reverse_proxy {$app} {
			header_up Host {$appHost}
			header_up X-Forwarded-Host {host}
		}
	}

	handle {
		reverse_proxy {$pds}
	}
}
CADDY);

        return self::SUCCESS;
    }
}
