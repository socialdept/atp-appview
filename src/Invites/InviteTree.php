<?php

namespace SocialDept\AtpAppview\Invites;

use Illuminate\Support\Collection;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Invites\Models\Invite;

/**
 * Where one account sits in the invite tree: the code it came in on, the
 * accounts above it, and the accounts it brought in. A code belongs to an
 * account through owner_did, and an account came in on a code through its
 * access row, so the tree is read from those two links.
 */
class InviteTree
{
    public function __construct(
        public readonly string $did,
        public readonly ?Access $access,
    ) {
    }

    /**
     * The code the account came in on, if it came in on one.
     */
    public function invite(): ?Invite
    {
        return $this->access?->invite_id === null ? null : Invite::query()->find($this->access->invite_id);
    }

    /**
     * The account holding the code it came in on. Null for a code from the
     * app or an operator, and for an account that came in without a code.
     */
    public function invitedBy(): ?string
    {
        return $this->invite()?->owner_did;
    }

    /**
     * The accounts above it, nearest first, up to one that came in without
     * another account's code.
     *
     * @return list<string>
     */
    public function ancestors(): array
    {
        $chain = [];
        $seen = [$this->did => true];
        $did = $this->invitedBy();

        while ($did !== null && ! isset($seen[$did])) {
            $chain[] = $did;
            $seen[$did] = true;
            $did = (new self($did, Access::query()->find($did)))->invitedBy();
        }

        return $chain;
    }

    /**
     * The accounts that came in on its codes, first in first.
     *
     * @return Collection<int, Access>
     */
    public function invitees(): Collection
    {
        return Access::query()
            ->whereIn('invite_id', Invite::query()->where('owner_did', $this->did)->select('id'))
            ->orderBy('admitted_at')
            ->orderBy('did')
            ->get();
    }

    /**
     * Everyone below it, depth first: each account, then the accounts it
     * brought in, before the next.
     *
     * @return list<string>
     */
    public function descendants(): array
    {
        $found = [];
        $seen = [$this->did => true];
        $walk = function (string $did) use (&$walk, &$found, &$seen): void {
            foreach ((new self($did, null))->invitees() as $invitee) {
                if (isset($seen[$invitee->did])) {
                    continue;
                }

                $seen[$invitee->did] = true;
                $found[] = $invitee->did;
                $walk($invitee->did);
            }
        };

        $walk($this->did);

        return $found;
    }
}
