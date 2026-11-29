<?php

namespace SocialDept\AtpAppview\Invites;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use SocialDept\AtpAppview\Invites\Models\Access;

/**
 * Everyone an account brought in, and everyone they brought in, depth
 * first, to act on together, as for a wave of spam accounts that came in
 * through one account's codes:
 *
 *     Invites::branch($did)->deny();
 *     Invites::branch($did)->withRoot()->revoke($moderator, 'Spam wave', takedown: true);
 */
class InviteBranch
{
    private bool $root = false;

    public function __construct(
        private readonly Invites $invites,
        public readonly string $did,
    ) {
    }

    /**
     * Include the account the branch starts from.
     */
    public function withRoot(bool $root = true): self
    {
        $this->root = $root;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function dids(): array
    {
        $below = $this->invites->tree($this->did)->descendants();

        return $this->root ? [$this->did, ...$below] : $below;
    }

    /**
     * Revoke every account's access. With $takedown, accounts on the hosting
     * feature's PDS are also taken down there.
     *
     * @return Collection<int, Access>
     */
    public function revoke(?Model $by = null, ?string $reason = null, bool $takedown = false): Collection
    {
        return collect($this->dids())->map(fn (string $did) => $this->invites->revoke($did, $by, $takedown, $reason));
    }

    /**
     * Stop every account earning codes, and disable the codes they hold.
     *
     * @return Collection<int, Access>
     */
    public function deny(): Collection
    {
        return collect($this->dids())->map(fn (string $did) => $this->invites->deny($did));
    }
}
