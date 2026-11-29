<?php

namespace SocialDept\AtpAppview\Hosting\SignUp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SocialDept\AtpAppview\Invites\Models\Access;
use SocialDept\AtpAppview\Invites\Models\Invite;
use SocialDept\AtpAppview\Invites\Models\InviteUse;
use Throwable;

/**
 * Records codes the PDS made without the app, such as an operator's with
 * pdsadmin, or ones an account earned on the PDS's own interval, so the app
 * knows them before anyone uses one and their sign-ups land in the tree.
 */
class PdsInviteCodes
{
    /**
     * Record a code the app does not know, in the PDS's inviteCode shape.
     * A code the app already has is left as it is, since the app's row is
     * the one every use is checked against.
     *
     * @param  array<string, mixed>  $code
     * @return Invite|null The new row, or null when the code was known or unreadable
     */
    public function record(array $code): ?Invite
    {
        $string = $code['code'] ?? null;

        if (! is_string($string) || $string === '' || Invite::query()->where('code', $string)->exists()) {
            return null;
        }

        $holder = is_string($code['forAccount'] ?? null) && str_starts_with($code['forAccount'], 'did:') ? $code['forAccount'] : null;
        $uses = array_values(array_filter((array) ($code['uses'] ?? []), fn ($use) => is_string($use['usedBy'] ?? null)));

        $source = match (true) {
            $holder === null => Invite::ISSUED,
            ($code['createdBy'] ?? null) === $holder => Invite::EARNED,
            default => Invite::GIFT,
        };

        $invite = new Invite();

        return DB::connection($invite->getConnectionName())->transaction(function () use ($invite, $string, $holder, $source, $code, $uses) {
            $invite->forceFill([
                'code' => $string,
                'source' => $source,
                'owner_did' => $holder,
                'max_uses' => max(1, (int) ($code['available'] ?? 0) + count($uses)),
                'uses' => count($uses),
                'on_pds' => true,
                'disabled_at' => ($code['disabled'] ?? false) ? CarbonImmutable::now() : null,
                'created_at' => $this->time($code['createdAt'] ?? null),
            ])->save();

            foreach ($uses as $use) {
                InviteUse::query()->create([
                    'invite_id' => $invite->id,
                    'did' => $use['usedBy'],
                    'path' => InviteUse::SIGN_UP,
                    'used_at' => $this->time($use['usedAt'] ?? null),
                ]);

                // An account that already has a row keeps it, so a revoked
                // account is not let in again by an old sign-up.
                if (! Access::query()->whereKey($use['usedBy'])->exists()) {
                    Access::query()->create([
                        'did' => $use['usedBy'],
                        'state' => Access::ADMITTED,
                        'via' => Access::VIA_INVITE,
                        'invite_id' => $invite->id,
                        'admitted_at' => $this->time($use['usedAt'] ?? null),
                    ]);
                }
            }

            return $invite;
        });
    }

    private function time(mixed $value): CarbonImmutable
    {
        try {
            return is_string($value) ? CarbonImmutable::parse($value) : CarbonImmutable::now();
        } catch (Throwable) {
            return CarbonImmutable::now();
        }
    }
}
