<?php

namespace SocialDept\AtpAppview\Hosting\Moderation;

/**
 * Moderation as code: a rule listens for events and acts on what it sees.
 * Rules are listed in atp-appview.hosting.moderation.rules and run as event listeners.
 * Every action a rule takes is logged with the rule as its cause.
 *
 *     class TakeDownScamLinks extends Rule
 *     {
 *         public function events(): array
 *         {
 *             return [RecordCreated::class];
 *         }
 *
 *         public function handle(object $event): void
 *         {
 *             if (ScamLinks::in($event->record)) {
 *                 $this->record($event->uri(), $event->cid)->because('Scam link')->takedown();
 *             }
 *         }
 *     }
 */
abstract class Rule
{
    private ?Moderation $moderation = null;

    /**
     * The event classes the rule runs on.
     *
     * @return list<class-string>
     */
    abstract public function events(): array;

    abstract public function handle(object $event): void;

    public function setModeration(Moderation $moderation): static
    {
        $this->moderation = $moderation;

        return $this;
    }

    protected function account(string $did): Subject
    {
        return $this->moderation()->account($did)->by(static::class);
    }

    protected function record(string $uri, ?string $cid = null): Subject
    {
        return $this->moderation()->record($uri, $cid)->by(static::class);
    }

    protected function blob(string $did, string $cid): Subject
    {
        return $this->moderation()->blob($did, $cid)->by(static::class);
    }

    /**
     * Runs one of the actions a config entry names: note, takedown, or tag:<name>.
     */
    protected function act(Subject $subject, string $action, string $reason): void
    {
        $subject->because($reason);

        if (str_starts_with($action, 'tag:')) {
            $tag = substr($action, 4);

            if (! in_array($tag, $subject->tags(), true)) {
                $subject->tag($tag);
            }

            return;
        }

        match ($action) {
            'note' => $subject->note($reason),
            'takedown' => $subject->already('takedown') ? null : $subject->takedown(),
            default => throw new \SocialDept\AtpAppview\Hosting\Exceptions\HostException("A rule action is note, takedown or tag:<name>, not \"{$action}\"."),
        };
    }

    private function moderation(): Moderation
    {
        return $this->moderation ??= app(\SocialDept\AtpAppview\Hosting\HostManager::class)->moderation();
    }
}
