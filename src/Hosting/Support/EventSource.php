<?php

namespace SocialDept\AtpAppview\Hosting\Support;

use SocialDept\AtpAppview\Hosting\Exceptions\HostException;

/**
 * Where change events come from: the proxy (default), or the PDS's firehose through appview:host:listen.
 */
final class EventSource
{
    public const PROXY = 'proxy';

    public const FIREHOSE = 'firehose';

    public static function current(): string
    {
        $source = (string) config('atp-appview.hosting.events.source', self::PROXY);

        if (! in_array($source, [self::PROXY, self::FIREHOSE], true)) {
            throw new HostException("atp-appview.hosting.events.source is proxy or firehose, not \"{$source}\".");
        }

        return $source;
    }

    public static function proxy(): bool
    {
        return self::current() === self::PROXY;
    }
}
