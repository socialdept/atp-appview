<?php

namespace SocialDept\AtpAppview\Hosting\Local;

use Carbon\CarbonImmutable;
use SocialDept\AtpAppview\Hosting\Contracts\HostDriver;
use SocialDept\AtpAppview\Hosting\Contracts\ListsInviteCodes;
use SocialDept\AtpAppview\Hosting\Data\Account;
use SocialDept\AtpAppview\Hosting\Data\AccountPage;
use SocialDept\AtpAppview\Hosting\Data\Capabilities;
use SocialDept\AtpAppview\Hosting\Exceptions\PdsRequestFailed;

/**
 * Bluesky's reference PDS, run next to the application by appview:host:serve and
 * driven through its admin API.
 */
class LocalDriver implements HostDriver, ListsInviteCodes
{
    public function __construct(
        private readonly AdminClient $client,
    ) {
    }

    public function capabilities(): Capabilities
    {
        return Capabilities::all();
    }

    public function issueInvite(int $uses = 1, ?string $forAccount = null): string
    {
        return (string) $this->client->post('com.atproto.server.createInviteCode', [
            'useCount' => max(1, $uses),
            ...($forAccount === null ? [] : ['forAccount' => $forAccount]),
        ])['code'];
    }

    public function inviteCodes(?string $cursor = null, int $limit = 500): array
    {
        $page = $this->client->get('com.atproto.admin.getInviteCodes', array_filter([
            'sort' => 'recent',
            'limit' => min(500, max(1, $limit)),
            'cursor' => $cursor,
        ], fn ($value) => $value !== null));

        return ['codes' => array_values((array) ($page['codes'] ?? [])), 'cursor' => $page['cursor'] ?? null];
    }

    public function disableInvites(array $codes): void
    {
        if ($codes === []) {
            return;
        }

        $this->client->post('com.atproto.admin.disableInviteCodes', ['codes' => array_values($codes)]);
    }

    public function account(string $did): ?Account
    {
        try {
            $info = $this->client->get('com.atproto.admin.getAccountInfo', ['did' => $did]);
            $status = $this->client->get('com.atproto.sync.getRepoStatus', ['did' => $did]);
        } catch (PdsRequestFailed $e) {
            if ($e->status === 400 && in_array($e->error, ['AccountNotFound', 'RepoNotFound', 'NotFound'], true)) {
                return null;
            }

            throw $e;
        }

        return $this->toAccount($info, $status);
    }

    public function accounts(?string $cursor = null, int $limit = 100): AccountPage
    {
        $page = $this->client->get('com.atproto.sync.listRepos', array_filter([
            'limit' => (string) min(max($limit, 1), 1000),
            'cursor' => $cursor,
        ]));

        $repos = (array) ($page['repos'] ?? []);
        $infos = [];

        foreach (array_chunk(array_column($repos, 'did'), 100) as $dids) {
            foreach ((array) ($this->client->get('com.atproto.admin.getAccountInfos', ['dids' => $dids])['infos'] ?? []) as $info) {
                $infos[$info['did']] = $info;
            }
        }

        $accounts = array_map(fn (array $repo) => $this->toAccount($infos[$repo['did']] ?? ['did' => $repo['did']], $repo), $repos);

        // The PDS sends a cursor with every page, the last one too. A short page is the last.
        $next = count($repos) < $limit ? null : ($page['cursor'] ?? null);

        return new AccountPage($accounts, is_string($next) ? $next : null);
    }

    public function takedown(string $did, ?string $reference = null): void
    {
        $this->client->post('com.atproto.admin.updateSubjectStatus', [
            'subject' => ['$type' => 'com.atproto.admin.defs#repoRef', 'did' => $did],
            'takedown' => array_filter(['applied' => true, 'ref' => $reference], fn ($value) => $value !== null),
        ]);
    }

    public function restore(string $did): void
    {
        $this->client->post('com.atproto.admin.updateSubjectStatus', [
            'subject' => ['$type' => 'com.atproto.admin.defs#repoRef', 'did' => $did],
            'takedown' => ['applied' => false],
        ]);
    }

    public function delete(string $did): void
    {
        $this->client->post('com.atproto.admin.deleteAccount', ['did' => $did]);
    }

    public function takedownRecord(string $uri, string $cid, ?string $reference = null): void
    {
        $this->subjectStatus(['$type' => 'com.atproto.repo.strongRef', 'uri' => $uri, 'cid' => $cid], true, $reference);
    }

    public function restoreRecord(string $uri, string $cid): void
    {
        $this->subjectStatus(['$type' => 'com.atproto.repo.strongRef', 'uri' => $uri, 'cid' => $cid], false);
    }

    public function takedownBlob(string $did, string $cid, ?string $reference = null): void
    {
        $this->subjectStatus(['$type' => 'com.atproto.admin.defs#repoBlobRef', 'did' => $did, 'cid' => $cid], true, $reference);
    }

    public function restoreBlob(string $did, string $cid): void
    {
        $this->subjectStatus(['$type' => 'com.atproto.admin.defs#repoBlobRef', 'did' => $did, 'cid' => $cid], false);
    }

    /**
     * @param  array<string, string>  $subject
     */
    private function subjectStatus(array $subject, bool $applied, ?string $reference = null): void
    {
        $this->client->post('com.atproto.admin.updateSubjectStatus', [
            'subject' => $subject,
            'takedown' => array_filter(['applied' => $applied, 'ref' => $applied ? $reference : null], fn ($value) => $value !== null),
        ]);
    }

    /**
     * @param  array<string, mixed>  $info  An admin account view
     * @param  array<string, mixed>  $repo  A repo status, from listRepos or getRepoStatus
     */
    private function toAccount(array $info, array $repo): Account
    {
        $created = $info['indexedAt'] ?? null;

        return new Account(
            did: (string) ($info['did'] ?? $repo['did']),
            handle: isset($info['handle']) && $info['handle'] !== 'handle.invalid' ? (string) $info['handle'] : null,
            email: isset($info['email']) ? (string) $info['email'] : null,
            active: (bool) ($repo['active'] ?? true),
            status: isset($repo['status']) ? (string) $repo['status'] : null,
            createdAt: is_string($created) ? CarbonImmutable::parse($created) : null,
            inviteCode: isset($info['invitedBy']['code']) ? (string) $info['invitedBy']['code'] : null,
            emailConfirmedAt: is_string($info['emailConfirmedAt'] ?? null) ? CarbonImmutable::parse($info['emailConfirmedAt']) : null,
        );
    }
}
