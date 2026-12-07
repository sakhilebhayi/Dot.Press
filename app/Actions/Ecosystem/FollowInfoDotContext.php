<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last, applies it with the
 * code that already does each half:
 * - joining, roles and names go to the sync the older sign-in uses (SyncTeamsFromInfoDot), in the shape it already
 *   reads: an owner or administrator creates the company's team here, a member joins one that exists, and a company
 *   that may not use Dot.Press is left as it is;
 * - a company the person holds here that InfoDot no longer lists is handed to ApplyInfoDotMembershipChange as a
 *   `member.removed`, the removal InfoDot's membership webhook already makes. That is the only way out: the team's
 *   owner here is never detached (`security.membership_owner_kept`), the membership row goes, a current team that was
 *   it is cleared, and `security.membership_removed` is written once. The sync's own revocation is switched off for
 *   this call, so nothing is removed twice. What the person could open through that company ends with the membership,
 *   because DeckAccess and the deck scopes answer from team_user on every request, open editors included. Decks,
 *   assets and share links stay with the company.
 *
 * An ordinary page load costs two cache reads and no write: the answer is applied only when it changed.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered. A different answer is applied whenever it arrives. */
    private const APPLIED_SECONDS = 86400;

    public function __construct(
        private PersonContext $context,
        private SyncTeamsFromInfoDot $sync,
        private ApplyInfoDotMembershipChange $membership,
    ) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn, revoke: false);
        $this->leaveUnlisted($user, $uuid, array_column($identity['teams'], 'uuid'));

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        if (request()->hasSession()) {
            EnsureCompanyEntitled::remember(request(), SyncTeamsFromInfoDot::personalEntitled($identity));
        }

        Cache::put($key, $fingerprint, self::APPLIED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * The companies the person holds here that InfoDot's answer does not list are left through the membership
     * webhook's own removal, one company at a time, named by InfoDot's id for the person (never by address).
     *
     * @param  list<string>  $listed
     */
    private function leaveUnlisted(User $user, string $personUuid, array $listed): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams');

        $unlisted = $user->allTeams()
            ->filter(fn (Team $team) => ! $team->personal_team && filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $listed, true));

        if ($unlisted->isEmpty()) {
            return;
        }

        foreach ($unlisted as $team) {
            ($this->membership)(['event' => 'member.removed', 'team_uuid' => (string) $team->infodot_team_uuid, 'user_uuid' => $personUuid]);
        }

        // The removal works on its own copy of the person: take up what it changed (the current team it cleared).
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam')->refresh();
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Press.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
