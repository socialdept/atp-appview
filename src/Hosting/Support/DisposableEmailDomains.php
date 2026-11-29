<?php

namespace SocialDept\AtpAppview\Hosting\Support;

/**
 * Email services that hand out throwaway inboxes (Mailinator, YOPmail and
 * thousands more), from the community disposable-email-domains blocklist,
 * plus the application's own additions and exceptions. The newest download
 * (appview:host:email-domains-update) is read when there is one, and the copy that
 * ships with the package (resources/data/README.md) otherwise.
 */
class DisposableEmailDomains
{
    /** @var array<string, true>|null */
    private ?array $domains = null;

    /**
     * @param  list<string>  $blocked  More domains to treat as disposable
     * @param  list<string>  $allowed  Domains to accept even when the list has them
     */
    public function __construct(
        private readonly string $bundled,
        private readonly ?string $downloaded,
        private readonly array $blocked = [],
        private readonly array $allowed = [],
    ) {
    }

    /**
     * Whether the address is on a disposable email service, a subdomain of one included.
     */
    public function matches(?string $email): bool
    {
        $at = strrchr((string) $email, '@');
        $domain = strtolower(trim($at === false ? '' : substr($at, 1)));

        if ($domain === '') {
            return false;
        }

        $labels = explode('.', $domain);

        while (count($labels) > 1) {
            $candidate = implode('.', $labels);

            if (in_array($candidate, $this->allowed, true)) {
                return false;
            }

            if (isset($this->domains()[$candidate])) {
                return true;
            }

            array_shift($labels);
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private function domains(): array
    {
        if ($this->domains !== null) {
            return $this->domains;
        }

        $path = $this->downloaded && is_file($this->downloaded) && filesize($this->downloaded) > 0 ? $this->downloaded : $this->bundled;
        $listed = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];

        return $this->domains = array_fill_keys(array_map('strtolower', [...$listed, ...$this->blocked]), true);
    }
}
