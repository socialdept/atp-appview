<?php

namespace SocialDept\AtpAppview\Hosting\Proxy\Hooks;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use SocialDept\AtpAppview\Hosting\Changes;
use SocialDept\AtpAppview\Hosting\Events\RecordWriting;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;
use SocialDept\AtpAppview\Hosting\Proxy\Hook;
use SocialDept\AtpAppview\Hosting\Support\EventSource;
use Symfony\Component\HttpFoundation\Response;

/**
 * Record writes, seen on their way to the PDS. Before each write,
 * RecordWriting lets a listener refuse it. Once the PDS has written it,
 * RecordCreated, RecordUpdated or RecordDeleted fire, and BlobReferenced for
 * each blob the record points at. Only when events come from the proxy.
 */
class RecordEvents extends Hook
{
    private const METHODS = [
        'com.atproto.repo.createRecord',
        'com.atproto.repo.putRecord',
        'com.atproto.repo.deleteRecord',
        'com.atproto.repo.applyWrites',
    ];

    /** @var array<int, list<array{action: string, collection: string, rkey: string|null, record: array<string, mixed>|null}>> */
    private array $pending = [];

    public function __construct(
        private readonly Changes $changes,
        private readonly Factory $http,
    ) {
    }

    public function methods(): array
    {
        return EventSource::proxy() ? self::METHODS : [];
    }

    public function before(Request $request): ?Response
    {
        $body = $this->body($request);
        $repo = (string) ($body['repo'] ?? '');
        $writes = $this->writes($this->method($request), $body, $repo);

        foreach ($writes as $write) {
            $event = new RecordWriting($repo, $write['action'], $write['collection'], $write['rkey'], $write['record']);
            Event::dispatch($event);

            if ($event->refusal() !== null) {
                return $this->error('InvalidRequest', $event->refusal());
            }
        }

        $this->pending[spl_object_id($request)] = $writes;

        return null;
    }

    public function after(Request $request, Response $response): Response
    {
        $writes = $this->pending[spl_object_id($request)] ?? [];
        unset($this->pending[spl_object_id($request)]);

        if (! $response->isSuccessful() || $writes === []) {
            return $response;
        }

        $answer = json_decode((string) $response->getContent(), true) ?: [];
        $results = $this->method($request) === 'com.atproto.repo.applyWrites'
            ? array_values((array) ($answer['results'] ?? []))
            : [$answer];
        $did = $this->did((string) ($this->body($request)['repo'] ?? ''), $results);

        if ($did === null) {
            return $response;
        }

        $ops = [];

        foreach ($writes as $i => $write) {
            $uri = (string) ($results[$i]['uri'] ?? '');
            $rkey = $write['rkey'] ?? (str_contains($uri, '/') ? substr($uri, strrpos($uri, '/') + 1) : null);

            if ($rkey === null) {
                continue;
            }

            $ops[] = [
                'action' => $write['action'],
                'collection' => $write['collection'],
                'rkey' => $rkey,
                'cid' => isset($results[$i]['cid']) ? (string) $results[$i]['cid'] : null,
                'record' => $write['record'],
            ];
        }

        $this->changes->handle([[
            'type' => 'commit',
            'did' => $did,
            'rev' => isset($answer['commit']['rev']) ? (string) $answer['commit']['rev'] : null,
            'seq' => null,
            'ops' => $ops,
        ]]);

        return $response;
    }

    private function method(Request $request): string
    {
        $path = $request->path();

        return substr($path, strrpos($path, '/') + 1);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array{action: string, collection: string, rkey: string|null, record: array<string, mixed>|null}>
     */
    private function writes(string $method, array $body, string $repo): array
    {
        $collection = (string) ($body['collection'] ?? '');
        $rkey = isset($body['rkey']) ? (string) $body['rkey'] : null;
        $record = is_array($body['record'] ?? null) ? $body['record'] : null;

        return match ($method) {
            'com.atproto.repo.createRecord' => [['action' => 'create', 'collection' => $collection, 'rkey' => $rkey, 'record' => $record]],
            'com.atproto.repo.putRecord' => [['action' => $this->exists($repo, $collection, (string) $rkey) ? 'update' : 'create', 'collection' => $collection, 'rkey' => $rkey, 'record' => $record]],
            'com.atproto.repo.deleteRecord' => [['action' => 'delete', 'collection' => $collection, 'rkey' => $rkey, 'record' => null]],
            'com.atproto.repo.applyWrites' => array_values(array_filter(array_map(fn ($write) => is_array($write) ? [
                'action' => match ($write['$type'] ?? null) {
                    'com.atproto.repo.applyWrites#create' => 'create',
                    'com.atproto.repo.applyWrites#update' => 'update',
                    'com.atproto.repo.applyWrites#delete' => 'delete',
                    default => '',
                },
                'collection' => (string) ($write['collection'] ?? ''),
                'rkey' => isset($write['rkey']) ? (string) $write['rkey'] : null,
                'record' => is_array($write['value'] ?? null) ? $write['value'] : null,
            ] : null, (array) ($body['writes'] ?? [])), fn ($write) => $write !== null && $write['action'] !== '')),
            default => [],
        };
    }

    /**
     * putRecord creates or replaces, and its answer does not say which, so the PDS is asked first.
     */
    private function exists(string $repo, string $collection, string $rkey): bool
    {
        if ($repo === '' || $collection === '' || $rkey === '') {
            return false;
        }

        $url = rtrim((string) config('atp-appview.hosting.local.url'), '/').'/xrpc/com.atproto.repo.getRecord?'
            .http_build_query(['repo' => $repo, 'collection' => $collection, 'rkey' => $rkey]);

        try {
            return $this->http->timeout(5)->get($url)->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The repo's DID: from a written record's URI, the repo itself, or the handle it names.
     *
     * @param  list<mixed>  $results
     */
    private function did(string $repo, array $results): ?string
    {
        foreach ($results as $result) {
            if (is_array($result) && preg_match('#^at://(did:[^/]+)/#', (string) ($result['uri'] ?? ''), $match)) {
                return $match[1];
            }
        }

        if (str_starts_with($repo, 'did:')) {
            return $repo;
        }

        return HostedAccount::query()->where('handle', strtolower($repo))->value('did');
    }
}
