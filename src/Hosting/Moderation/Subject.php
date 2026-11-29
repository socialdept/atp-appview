<?php

namespace SocialDept\AtpAppview\Hosting\Moderation;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use SocialDept\AtpAppview\Hosting\Events\ModerationActionTaken;
use SocialDept\AtpAppview\Hosting\Exceptions\HostException;
use SocialDept\AtpAppview\Hosting\HostManager;
use SocialDept\AtpAppview\Hosting\Labels\Labels;
use SocialDept\AtpAppview\Hosting\Models\ModerationEvent;
use SocialDept\AtpAppview\Invites\Invites;

/**
 * An account, a record or a blob, and the actions that can be taken on it.
 * Every action is logged in atp_host_moderation_events and fires
 * ModerationActionTaken:
 *
 *     Host::moderation()->account($did)->by($moderator)->because('Spam reports')->takedown();
 *     Host::moderation()->record($uri)->tag('review');
 */
class Subject
{
    private ?string $causerType = null;

    private ?string $causerId = null;

    private ?string $reason = null;

    /** @var array<string, mixed> */
    private array $meta = [];

    /**
     * @param  string  $type  account, record or blob
     * @param  string  $subject  A DID, an at:// URI, or did/cid
     */
    public function __construct(
        private readonly HostManager $host,
        public readonly string $type,
        public readonly string $subject,
        public readonly string $did,
        private ?string $cid = null,
    ) {
    }

    /**
     * Who or what is acting: an application user, or a rule class.
     */
    public function by(Model|string|null $causer): self
    {
        [$this->causerType, $this->causerId] = match (true) {
            $causer instanceof Model => [$causer->getMorphClass(), (string) $causer->getKey()],
            is_string($causer) => ['rule', $causer],
            default => [null, null],
        };

        return $this;
    }

    public function because(?string $reason): self
    {
        $this->reason = $reason;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function with(array $meta): self
    {
        $this->meta = $meta + $this->meta;

        return $this;
    }

    /**
     * The account earns no more codes, and the codes it holds are disabled.
     */
    public function denyInvites(): ModerationEvent
    {
        app(Invites::class)->deny($this->did);

        return $this->log('deny_invites');
    }

    public function allowInvites(): ModerationEvent
    {
        app(Invites::class)->allow($this->did);

        return $this->log('allow_invites');
    }

    public function note(string $note): ModerationEvent
    {
        return $this->because($note)->log('note');
    }

    /**
     * A private marker for the team, such as review or watch. Nothing changes on the PDS.
     */
    public function tag(string $tag): ModerationEvent
    {
        return $this->log('tag', $tag);
    }

    public function untag(string $tag): ModerationEvent
    {
        return $this->log('untag', $tag);
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        $tags = [];

        foreach ($this->history()->sortBy('id') as $event) {
            if ($event->action === 'tag') {
                $tags[$event->tag] = true;
            } elseif ($event->action === 'untag') {
                unset($tags[$event->tag]);
            }
        }

        return array_keys($tags);
    }

    public function takedown(): ModerationEvent
    {
        $reference = $this->reason ? mb_substr($this->reason, 0, 120) : null;

        match ($this->type) {
            'account' => $this->host->takedown($this->did, $reference),
            'record' => $this->host->driver()->takedownRecord($this->subject, $this->cid(), $reference),
            'blob' => $this->host->driver()->takedownBlob($this->did, (string) $this->cid, $reference),
        };

        return $this->log('takedown');
    }

    public function restore(): ModerationEvent
    {
        match ($this->type) {
            'account' => $this->host->restore($this->did),
            'record' => $this->host->driver()->restoreRecord($this->subject, $this->cid()),
            'blob' => $this->host->driver()->restoreBlob($this->did, (string) $this->cid),
        };

        return $this->log('restore');
    }

    /**
     * Deletes the account. Records and blobs are taken down instead.
     */
    public function delete(): ModerationEvent
    {
        if ($this->type !== 'account') {
            throw new HostException('Only an account can be deleted. Take a record or a blob down instead.');
        }

        $this->host->delete($this->did);

        return $this->log('delete');
    }

    /**
     * Every action on this subject, newest first.
     *
     * @return Collection<int, ModerationEvent>
     */
    public function history(): Collection
    {
        return ModerationEvent::query()
            ->where('subject_type', $this->type)
            ->where('subject', $this->subject)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Whether this action was already taken on the subject, by this causer when one is set, since a time if given.
     */
    public function already(string $action, ?DateTimeInterface $since = null, ?string $tag = null): bool
    {
        return ModerationEvent::query()
            ->where('subject_type', $this->type)
            ->where('subject', $this->subject)
            ->where('action', $action)
            ->when($tag !== null, fn ($q) => $q->where('tag', $tag))
            ->when($this->causerType !== null, fn ($q) => $q->where('causer_type', $this->causerType)->where('causer_id', $this->causerId))
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->exists();
    }

    private function log(string $action, ?string $tag = null): ModerationEvent
    {
        $event = ModerationEvent::query()->create([
            'subject_type' => $this->type,
            'subject' => $this->subject,
            'did' => $this->did,
            'cid' => $this->cid,
            'action' => $action,
            'tag' => $tag,
            'reason' => $this->reason,
            'causer_type' => $this->causerType,
            'causer_id' => $this->causerId,
            'meta' => $this->meta ?: null,
            'created_at' => now(),
        ]);

        Event::dispatch(new ModerationActionTaken($event));

        return $event;
    }

    /**
     * A record's CID, given or looked up on the PDS. Takedowns name the exact version.
     */
    private function cid(): string
    {
        if ($this->cid) {
            return $this->cid;
        }

        // A record that was taken down is hidden from getRecord, so its restore takes the CID the takedown used.
        $logged = ModerationEvent::query()->where('subject_type', 'record')->where('subject', $this->subject)->whereNotNull('cid')->latest('id')->value('cid');

        if ($logged) {
            return $this->cid = $logged;
        }

        $label = app(Labels::class)->for($this->did)->firstWhere('uri', $this->subject);

        if ($label?->cid) {
            return $this->cid = $label->cid;
        }

        [, , $did, $collection, $rkey] = explode('/', $this->subject, 5) + [null, null, null, null, null];
        $response = app(\Illuminate\Http\Client\Factory::class)->timeout(5)->get(
            rtrim((string) config('atp-appview.hosting.local.url'), '/').'/xrpc/com.atproto.repo.getRecord',
            ['repo' => $did, 'collection' => $collection, 'rkey' => $rkey],
        );

        return $this->cid = (string) ($response->json('cid') ?? throw new HostException("{$this->subject} is not on the PDS."));
    }
}
