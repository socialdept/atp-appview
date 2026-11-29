<?php

namespace SocialDept\AtpAppview\Hosting\Events;

/**
 * A record is about to be written to the PDS, through the proxy. A listener
 * can refuse it, and the PDS never sees the write:
 *
 *     Event::listen(function (RecordWriting $write) {
 *         if (Spam::matches($write->record)) {
 *             $write->refuse('This post was not published.');
 *         }
 *     });
 *
 * The repo is the one the request names. The PDS still checks that the
 * caller may write to it, so a refusal is the only thing a false repo can cause.
 */
class RecordWriting
{
    private ?string $refusal = null;

    /**
     * @param  string  $action  create, update or delete
     * @param  string|null  $rkey  Null for a create that lets the PDS pick the key
     * @param  array<string, mixed>|null  $record  Null on a delete
     */
    public function __construct(
        public readonly string $repo,
        public readonly string $action,
        public readonly string $collection,
        public readonly ?string $rkey,
        public readonly ?array $record,
    ) {
    }

    public function refuse(string $message): void
    {
        $this->refusal ??= $message;
    }

    public function refusal(): ?string
    {
        return $this->refusal;
    }
}
