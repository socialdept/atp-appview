<?php

namespace SocialDept\AtpAppview\Hosting\Events;

/**
 * A record written on the PDS points at a blob, such as an image in a post
 * or an avatar. Fired once per blob in each created or updated record.
 */
class BlobReferenced
{
    public function __construct(
        public readonly string $did,
        public readonly string $uri,
        public readonly string $cid,
        public readonly ?string $mimeType,
        public readonly ?int $size,
        public readonly ?int $seq,
    ) {
    }
}
