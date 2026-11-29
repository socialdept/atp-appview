<?php

namespace SocialDept\AtpAppview\Hosting\Firehose;

use Closure;
use RuntimeException;
use SocialDept\AtpCbor\Core\CAR;
use SocialDept\AtpCbor\Core\CBOR;
use SocialDept\AtpCbor\Core\CID;
use SocialDept\AtpSignals\Streams\Stream;
use Throwable;

/**
 * The PDS's own com.atproto.sync.subscribeRepos, decoded into plain arrays.
 * Batches hold one item per frame, in order:
 *
 *     ['type' => 'commit', 'seq', 'did', 'rev', 'time', 'ops' => [['action', 'collection', 'rkey', 'cid', 'record'], ...]]
 *     ['type' => 'identity', 'seq', 'did', 'handle', 'time']
 *     ['type' => 'account', 'seq', 'did', 'active', 'status', 'time']
 *
 * Records come decoded, with links as ['$link' => cid]. Signatures and
 * proofs are not checked: the stream is the application's own PDS, read on
 * localhost.
 *
 * @see Stream for batching, reconnecting and the cursor
 */
class RepoStream extends Stream
{
    /**
     * @param  string  $endpoint  The PDS, such as http://127.0.0.1:2583
     */
    public function __construct(
        protected string $endpoint,
        int $batchSize = 100,
        float $batchWait = 0.25,
        int $idleTimeout = 120,
        int $maxBackoff = 60,
        ?Closure $connections = null,
    ) {
        parent::__construct($batchSize, $batchWait, $idleTimeout, $maxBackoff, $connections);
    }

    public function url(?int $cursor): string
    {
        $url = preg_replace('#^http(s?)://#', 'ws$1://', rtrim($this->endpoint, '/')).'/xrpc/com.atproto.sync.subscribeRepos';

        // cursor=0 asks for every event the PDS still keeps. Without one, the stream starts at the live tail.
        return $cursor !== null && $cursor >= 0 ? "{$url}?cursor={$cursor}" : $url;
    }

    /**
     * @throws RuntimeException for an error frame, such as FutureCursor or ConsumerTooSlow
     */
    protected function decode(string $frame): array
    {
        [$header, $body] = CBOR::decodeAll($frame) + [null, null];

        if (! is_array($header) || ! is_array($body)) {
            return [];
        }

        if (($header['op'] ?? null) === -1) {
            throw new RuntimeException('PDS firehose error '.($body['error'] ?? 'unknown').': '.($body['message'] ?? ''));
        }

        if (($header['t'] ?? null) === '#info') {
            return ['info' => [(string) ($body['name'] ?? ''), $body['message'] ?? null]];
        }

        $seq = isset($body['seq']) ? (int) $body['seq'] : null;

        $item = match ($header['t'] ?? null) {
            '#commit' => $this->commit($body),
            '#identity' => ['type' => 'identity', 'did' => (string) ($body['did'] ?? ''), 'handle' => isset($body['handle']) ? (string) $body['handle'] : null],
            '#account' => ['type' => 'account', 'did' => (string) ($body['did'] ?? ''), 'active' => (bool) ($body['active'] ?? false), 'status' => isset($body['status']) ? (string) $body['status'] : null],
            default => null,
        };

        if ($item === null || $item['did'] === '') {
            return [];
        }

        return ['items' => [$item + ['seq' => $seq, 'time' => isset($body['time']) ? (string) $body['time'] : null]], 'seq' => $seq];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function commit(array $body): array
    {
        $blocks = [];

        if (is_string($body['blocks'] ?? null) && $body['blocks'] !== '') {
            try {
                $blocks = CAR::blockMap($body['blocks']);
            } catch (Throwable) {
                $blocks = [];
            }
        }

        $ops = [];

        foreach ((array) ($body['ops'] ?? []) as $op) {
            if (! is_array($op) || ! is_string($op['path'] ?? null) || ! str_contains($op['path'], '/')) {
                continue;
            }

            [$collection, $rkey] = explode('/', $op['path'], 2);
            $cid = self::cid($op['cid'] ?? null);
            $record = null;

            if ($cid !== null && isset($blocks[$cid])) {
                $decoded = CBOR::decode($blocks[$cid]);
                $record = is_array($decoded) ? self::links($decoded) : null;
            }

            $ops[] = [
                'action' => (string) ($op['action'] ?? ''),
                'collection' => $collection,
                'rkey' => $rkey,
                'cid' => $cid,
                'record' => $record,
            ];
        }

        return [
            'type' => 'commit',
            'did' => (string) ($body['repo'] ?? ''),
            'rev' => isset($body['rev']) ? (string) $body['rev'] : null,
            'ops' => $ops,
        ];
    }

    private static function cid(mixed $value): ?string
    {
        return match (true) {
            $value instanceof CID => $value->toString(),
            is_string($value) && $value !== '' => $value,
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function links(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof CID) {
                $data[$key] = ['$link' => $value->toString()];
            } elseif (is_array($value)) {
                $data[$key] = self::links($value);
            }
        }

        return $data;
    }
}
