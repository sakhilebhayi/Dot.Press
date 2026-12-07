<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Press' users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens. With
 * Dot Connect switched on (R-81) the person joins the companies InfoDot lists for them after signing in, through the
 * same sync the older sign-in uses; with it off no team membership is touched.
 */
class PressProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    /**
     * Case variants of one address can exist from before addresses were lower-cased. Pick the same one every time, in
     * the same order as Sharing::findPerson and the membership webhook (EA-8 R1-12): the account linked to InfoDot
     * first, then the oldest. With one account (the normal case) the order changes nothing. The resolver only asks
     * this after no account is linked to the signing-in person's own InfoDot id, so a linked variant found here belongs
     * to another InfoDot person, and refusing with account_linked_elsewhere is the safe answer for that address.
     */
    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])
            ->orderByRaw('case when infodot_user_uuid is null then 1 else 0 end')
            ->orderBy('id')
            ->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // Company teams are not in the OIDC token (phase 3/4): InfoDot's membership webhook carries removals and role
        // changes (ApplyInfoDotMembershipChange). The personal workspace is made at creation. R-81: with Dot Connect on
        // the companies are read from InfoDot here (followBusinessContext).
        // InfoDot owns the email address (EA-1 S-01): keep the local copy in step with its verified claim, so sharing,
        // invitations and membership changes, which find people by address, always find this person. Never take an
        // address another local account already holds.
        if (! $user instanceof User) {
            return;
        }

        $this->followBusinessContext($user);

        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $email === mb_strtolower((string) $user->email)) {
            return;
        }

        if (User::query()->whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->getKey())->exists()) {
            Log::warning('security.sso_email_sync_skipped', ['user_id' => $user->id, 'reason' => 'address held by another account']);

            return;
        }

        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        Log::info('security.sso_email_synced', ['user_id' => $user->id]);
    }

    /**
     * R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they are
     * working in. With Connect off this reads nothing. If InfoDot cannot be asked they land where they were, and their
     * next page asks again.
     */
    private function followBusinessContext(User $user): void
    {
        try {
            app(FollowInfoDotContext::class)($user, atSignIn: true);
            $user->unsetRelation('currentTeam');
        } catch (ConnectUnavailable $e) {
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
