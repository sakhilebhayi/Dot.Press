<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a membership change InfoDot has just made (MembershipWebhookController), so access ends in seconds rather
 * than at the person's next sign-in (EA-1 S-02).
 *
 * - member.removed: detach the person from the linked company team and clear it as their current team if it was.
 * - member.role_changed: set the person's role here with the same mapping as sign-in (SyncTeamsFromInfoDot::localRole).
 * - team.deleted: detach everyone but the team's local owner and unlink the team. Decks are never deleted.
 *
 * The team's local owner is never detached (a warning is logged instead). Unknown teams and people are ignored without a
 * word, so the caller learns nothing about who exists here. Every event is idempotent. Access is worked out from
 * team_user on every request (DeckAccess, DeckAccessScope), so a detached person's next request is already refused.
 */
class ApplyInfoDotMembershipChange
{
    /** @param  array{event: string, team_uuid: string, email?: string|null, user_uuid?: string|null, role?: string|null}  $change */
    public function __invoke(array $change): void
    {
        DB::transaction(function () use ($change) {
            $team = Team::query()->where('infodot_team_uuid', $change['team_uuid'])->lockForUpdate()->first();

            if (! $team) {
                return;
            }

            match ($change['event']) {
                'member.removed' => $this->people($change)->each(fn (User $user) => $this->remove($team, $user, 'member.removed')),
                'member.role_changed' => $this->changeRole($team, $this->person($change), (string) ($change['role'] ?? '')),
                'team.deleted' => $this->unlink($team),
                default => null,
            };
        });
    }

    /**
     * The local accounts a change may be about. InfoDot's user uuid wins when it is sent: the person cannot change it,
     * unlike an address. Otherwise the address, in any letter case, never an account linked to another InfoDot user.
     *
     * @param  array<string, mixed>  $change
     * @return Collection<int, User>
     */
    private function candidates(array $change): Collection
    {
        $uuid = filled($change['user_uuid'] ?? null) ? (string) $change['user_uuid'] : null;

        if ($uuid !== null && ($linked = User::query()->where('infodot_user_uuid', $uuid)->first())) {
            return collect([$linked]);
        }

        if (! filled($change['email'] ?? null)) {
            return collect();
        }

        return User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $change['email']))])
            ->orderBy('id')
            ->get()
            ->reject(fn (User $user) => $uuid !== null && filled($user->infodot_user_uuid) && $user->infodot_user_uuid !== $uuid)
            ->values();
    }

    /**
     * The one person a change is about: the only candidate, else the only candidate linked to InfoDot. Case variants of
     * one address with no single InfoDot-linked account are ambiguous, and nothing is done for them.
     *
     * @param  array<string, mixed>  $change
     */
    private function person(array $change): ?User
    {
        $candidates = $this->candidates($change);

        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        $linked = $candidates->filter(fn (User $user) => filled($user->infodot_user_uuid));

        if ($linked->count() === 1) {
            return $linked->first();
        }

        Log::warning('security.membership_person_ambiguous', ['event' => $change['event'], 'user_ids' => $candidates->pluck('id')->all()]);

        return null;
    }

    /**
     * Who a removal applies to. With an ambiguous address it fails closed: every case variant loses the membership,
     * since leaving a removed person in is worse than asking someone to be invited again.
     *
     * @param  array<string, mixed>  $change
     * @return Collection<int, User>
     */
    private function people(array $change): Collection
    {
        $person = $this->person($change);

        return $person ? collect([$person]) : $this->candidates($change);
    }

    private function remove(Team $team, User $user, string $reason): void
    {
        if ((int) $team->user_id === $user->id) {
            Log::warning('security.membership_owner_kept', ['team_id' => $team->id, 'user_id' => $user->id, 'reason' => $reason]);

            return;
        }

        if (! $team->users()->where('users.id', $user->id)->exists()) {
            return;
        }

        $team->users()->detach($user->id);

        if ((int) $user->current_team_id === $team->id) {
            $user->forceFill(['current_team_id' => null])->save();
        }

        Log::info('security.membership_removed', ['team_id' => $team->id, 'user_id' => $user->id, 'reason' => $reason]);
    }

    private function changeRole(Team $team, ?User $user, string $infodotRole): void
    {
        if (! $user || (int) $team->user_id === $user->id || ! $team->users()->where('users.id', $user->id)->exists()) {
            return;
        }

        $team->users()->updateExistingPivot($user->id, ['role' => SyncTeamsFromInfoDot::localRole($infodotRole)]);
        Log::info('security.membership_role_changed', ['team_id' => $team->id, 'user_id' => $user->id]);
    }

    private function unlink(Team $team): void
    {
        foreach ($team->users()->get() as $member) {
            if ($member instanceof User) {
                $this->remove($team, $member, 'team.deleted');
            }
        }

        $team->forceFill(['infodot_team_uuid' => null])->save();
    }
}
