<?php

namespace SocialDept\AtpAppview\Hosting\Console;

use Illuminate\Console\Command;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\Proxy\Hooks;
use SocialDept\AtpAppview\Hosting\Proxy\Routing;

class NginxCommand extends Command
{
    protected $signature = 'appview:host:nginx
        {--app= : Where nginx reaches this application, such as https://127.0.0.1. Defaults to app.url}
        {--listen=443 ssl : The listen directive\'s address and options}
        {--certificate= : The certificate for the hostname and the handle wildcard}
        {--certificate-key= : Its key}';

    protected $description = 'Print the nginx site that puts the PDS and its hooks on the public hostname';

    public function handle(Hooks $hooks): int
    {
        try {
            $routing = Routing::from($hooks, $this->option('app'));
        } catch (HostException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $tls = $this->option('certificate')
            ? "    ssl_certificate \"{$this->option('certificate')}\";\n    ssl_certificate_key \"{$this->option('certificate-key')}\";\n"
            : "    # ssl_certificate and ssl_certificate_key for {$routing->hostname} and *.{$routing->handleDomain} go here.\n";

        $https = str_starts_with($routing->app, 'https://')
            ? "        proxy_ssl_server_name on;\n        proxy_ssl_name {$routing->appHost};\n"
            : '';

        $hooked = implode("\n", array_map(fn (string $path) => <<<NGINX
    location = {$path} {
        rewrite ^ {$routing->prefix}\$uri break;
        proxy_pass {$routing->app};
        proxy_set_header Host {$routing->appHost};
        proxy_set_header X-Forwarded-Host \$host;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
{$https}    }

NGINX, $routing->paths));

        $this->line(<<<NGINX
# The PDS for atp-appview's hosting feature. Requests with hooks go through the application, the
# rest, the firehose included, go straight to the PDS on {$routing->pds}.
# Handles under {$routing->handleDomain} resolve through the PDS's /.well-known/atproto-did,
# so the certificate needs the wildcard too.
map \$http_upgrade \$atp_host_connection {
    default upgrade;
    '' close;
}

server {
    listen {$this->option('listen')};
    server_name {$routing->hostname} *.{$routing->handleDomain};
{$tls}    client_max_body_size 100M;

{$hooked}
    location / {
        proxy_pass http://{$routing->pds};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$atp_host_connection;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 1h;
    }
}
NGINX);

        return self::SUCCESS;
    }
}
