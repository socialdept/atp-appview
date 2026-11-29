<?php

namespace SocialDept\AtpAppview\Hosting\Proxy;

use Illuminate\Contracts\Container\Container;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * The hooks named in atp-appview.hosting.proxy.hooks, built from the container.
 */
class Hooks
{
    /** @var list<Hook>|null */
    private ?array $hooks = null;

    /**
     * @param  list<class-string<Hook>>  $classes
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $classes,
    ) {
    }

    /**
     * @return list<Hook>
     */
    public function all(): array
    {
        return $this->hooks ??= array_map(function (string $class) {
            $hook = $this->container->make($class);

            if (! $hook instanceof Hook) {
                throw new HostException("{$class} in atp-appview.hosting.proxy.hooks does not extend ".Hook::class.'.');
            }

            return $hook;
        }, array_values($this->classes));
    }

    /**
     * @return list<Hook>
     */
    public function for(string $method): array
    {
        return array_values(array_filter($this->all(), fn (Hook $hook) => in_array($method, $hook->methods(), true)));
    }

    /**
     * Every method or path some hook runs on, for the web server's routing.
     *
     * @return list<string>
     */
    public function methods(): array
    {
        $methods = array_merge(...array_map(fn (Hook $hook) => $hook->methods(), $this->all()), ...[[]]);

        return array_values(array_unique($methods));
    }
}
