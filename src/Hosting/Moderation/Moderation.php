<?php

namespace SocialDept\AtpAppview\Hosting\Moderation;

use Illuminate\Support\Collection;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Labels\Labels;
use SocialDept\AtpAppview\Hosting\Models\ModerationEvent;

/**
 * Moderation on the PDS's accounts, records and blobs.
 */
class Moderation
{
    public function __construct(
        private readonly HostManager $host,
    ) {
    }

    public function account(string $did): Subject
    {
        return new Subject($this->host, 'account', $did, $did);
    }

    /**
     * @param  string  $uri  at://did/collection/rkey
     * @param  string|null  $cid  The version to act on. Looked up when left out.
     */
    public function record(string $uri, ?string $cid = null): Subject
    {
        $did = Labels::subject($uri);

        if ($did === null || $did === $uri) {
            throw new HostException("{$uri} is not a record URI.");
        }

        return new Subject($this->host, 'record', $uri, $did, $cid);
    }

    public function blob(string $did, string $cid): Subject
    {
        return new Subject($this->host, 'blob', "{$did}/{$cid}", $did, $cid);
    }

    /**
     * Every action on an account and its records and blobs, newest first.
     *
     * @return Collection<int, ModerationEvent>
     */
    public function history(string $did): Collection
    {
        return ModerationEvent::query()->where('did', $did)->orderByDesc('id')->get();
    }
}
