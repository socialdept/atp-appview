<?php

namespace SocialDept\AtpAppview\Hosting\Local;

use SocialDept\AtpAppview\Hosting\Enums\SignUpMode;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * The environment the reference PDS runs with, built from atp-appview.hosting.local and
 * the PDS's secrets.
 */
class PdsEnvironment
{
    /**
     * @param  array<string, mixed>  $config  atp-appview.hosting.local
     */
    public function __construct(
        private readonly array $config,
        private readonly ?string $hostname,
        private readonly ?string $handleDomain,
        private readonly Secrets $secrets,
        private readonly SignUpMode $mode = SignUpMode::Managed,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        if (! $this->hostname || ! $this->handleDomain) {
            throw new HostException('Set ATP_APPVIEW_HOSTING_HOSTNAME and ATP_APPVIEW_HOSTING_HANDLE_DOMAIN before starting the PDS.');
        }

        $email = $this->config['email'] ?? [];
        $appview = $this->config['appview'] ?? [];
        $devMode = (bool) ($this->config['dev_mode'] ?? false);

        $environment = [
            'PDS_HOSTNAME' => $this->hostname,
            'PDS_PORT' => '3000',
            'PDS_SERVICE_HANDLE_DOMAINS' => '.'.ltrim($this->handleDomain, '.'),
            'PDS_DATA_DIRECTORY' => '/pds',
            'PDS_BLOBSTORE_DISK_LOCATION' => '/pds/blocks',
            'PDS_DID_PLC_URL' => (string) $this->config['plc_url'],
            'PDS_JWT_SECRET' => $this->secrets->jwtSecret(),
            'PDS_ADMIN_PASSWORD' => $this->secrets->adminPassword(),
            'PDS_PLC_ROTATION_KEY_K256_PRIVATE_KEY_HEX' => $this->secrets->plcRotationKey(),
            'PDS_INVITE_REQUIRED' => $this->mode->requiresInvite() ? 'true' : 'false',
            'PDS_CRAWLERS' => implode(',', (array) ($this->config['crawlers'] ?? [])),
            'LOG_ENABLED' => 'true',
        ];

        if (! empty($appview['url']) && ! empty($appview['did'])) {
            $environment['PDS_BSKY_APP_VIEW_URL'] = (string) $appview['url'];
            $environment['PDS_BSKY_APP_VIEW_DID'] = (string) $appview['did'];
        }

        if (! empty($email['smtp_url'])) {
            $environment['PDS_EMAIL_SMTP_URL'] = (string) $email['smtp_url'];
            $environment['PDS_EMAIL_FROM_ADDRESS'] = (string) ($email['from'] ?: "noreply@{$this->handleDomain}");
        }

        if ($devMode) {
            $environment['PDS_DEV_MODE'] = 'true';
            $environment['PDS_DISABLE_SSRF_PROTECTION'] = 'true';
        }

        foreach ((array) ($this->config['environment'] ?? []) as $name => $value) {
            $environment[(string) $name] = (string) $value;
        }

        return $environment;
    }
}
