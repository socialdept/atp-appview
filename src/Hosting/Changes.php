<?php

namespace SocialDept\AtpAppview\Hosting;

use Illuminate\Support\Facades\Event;
use SocialDept\AtpAppview\Hosting\Events\AccountActivated;
use SocialDept\AtpAppview\Hosting\Events\AccountDeactivated;
use SocialDept\AtpAppview\Hosting\Events\BlobReferenced;
use SocialDept\AtpAppview\Hosting\Events\HandleChanged;
use SocialDept\AtpAppview\Hosting\Events\RecordCreated;
use SocialDept\AtpAppview\Hosting\Events\RecordDeleted;
use SocialDept\AtpAppview\Hosting\Events\RecordUpdated;
use SocialDept\AtpAppview\Hosting\Models\HostedAccount;

/**
 * Turns changes on the PDS into Laravel events, and keeps atp_host_accounts
 * in step with the handles and statuses they carry. The changes come from
 * the proxy or from the firehose (atp-appview.hosting.events.source), in the same shape:
 *
 *     ['type' => 'commit', 'did', 'rev', 'seq', 'ops' => [['action', 'collection', 'rkey', 'cid', 'record'], ...]]
 *     ['type' => 'identity', 'did', 'handle', 'seq']
 *     ['type' => 'account', 'did', 'active', 'status', 'seq']
 *
 * Every account a change names gets a row, linked to a user or not. Events
 * go through the Event facade, so a listener or a fake added late still sees them.
 */
class Changes
{
    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function handle(array $items): void
    {
        foreach ($items as $item) {
            match ($item['type'] ?? null) {
                'commit' => $this->commit($item),
                'identity' => $this->identity($item),
                'account' => $this->account($item),
                default => null,
            };
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function commit(array $item): void
    {
        foreach ($item['ops'] as $op) {
            $class = match ($op['action']) {
                'create' => RecordCreated::class,
                'update' => RecordUpdated::class,
                'delete' => RecordDeleted::class,
                default => null,
            };

            if ($class === null) {
                continue;
            }

            $event = new $class($item['did'], $op['collection'], $op['rkey'], $op['cid'], $op['record'], $item['rev'], $item['seq']);
            Event::dispatch($event);

            if ($op['action'] !== 'delete' && is_array($op['record'])) {
                foreach (self::blobs($op['record']) as $blob) {
                    Event::dispatch(new BlobReferenced($item['did'], $event->uri(), $blob['cid'], $blob['mimeType'], $blob['size'], $item['seq']));
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function identity(array $item): void
    {
        $account = HostedAccount::query()->firstOrNew(['did' => $item['did']]);
        $previous = $account->handle;
        $handle = $item['handle'] === 'handle.invalid' ? null : $item['handle'];

        if ($account->exists && $previous === $handle) {
            return;
        }

        $account->handle = $handle;
        $account->save();

        if ($previous !== null && $previous !== $handle) {
            Event::dispatch(new HandleChanged($item['did'], $previous, $handle, $item['seq']));
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function account(array $item): void
    {
        $account = HostedAccount::query()->firstOrNew(['did' => $item['did']]);
        $account->forceFill(['active' => $item['active'], 'status' => $item['active'] ? null : $item['status']])->save();

        $class = $item['active'] ? AccountActivated::class : AccountDeactivated::class;
        Event::dispatch(new $class($item['did'], $item['active'], $item['active'] ? null : $item['status'], $item['seq']));
    }

    /**
     * Every blob a record points at, wherever it sits in the record.
     *
     * @param  array<mixed>  $value
     * @return list<array{cid: string, mimeType: string|null, size: int|null}>
     */
    public static function blobs(array $value): array
    {
        if (($value['$type'] ?? null) === 'blob' && is_array($value['ref'] ?? null) && is_string($value['ref']['$link'] ?? null)) {
            return [[
                'cid' => $value['ref']['$link'],
                'mimeType' => isset($value['mimeType']) ? (string) $value['mimeType'] : null,
                'size' => isset($value['size']) ? (int) $value['size'] : null,
            ]];
        }

        $found = [];

        foreach ($value as $child) {
            if (is_array($child)) {
                array_push($found, ...self::blobs($child));
            }
        }

        return $found;
    }
}
