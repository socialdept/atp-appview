<?php

namespace SocialDept\AtpAppview\Hosting\Events;

/**
 * A record written to or removed from an account on the PDS, from its firehose.
 */
abstract class RecordEvent
{
    /**
     * @param  array<string, mixed>|null  $record  The record, with links as ['$link' => cid]. Null on a delete.
     */
    public function __construct(
        public readonly string $did,
        public readonly string $collection,
        public readonly string $rkey,
        public readonly ?string $cid,
        public readonly ?array $record,
        public readonly ?string $rev,
        public readonly ?int $seq,
    ) {
    }

    public function uri(): string
    {
        return "at://{$this->did}/{$this->collection}/{$this->rkey}";
    }
}
