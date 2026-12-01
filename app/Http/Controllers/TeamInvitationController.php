<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Jetstream\Contracts\AddsTeamMembers;
use Laravel\Jetstream\Http\Controllers\TeamInvitationController as JetstreamTeamInvitationController;
use Laravel\Jetstream\Jetstream;

/**
 * Accepting a team invitation (GET /team-invitations/{invitation}, signed). Jetstream's own controller adds whoever
 * holds the invited address, not the person who clicked; here the signed-in person joins, and only when the invitation
 * was sent to their own address (any letter case). Anyone else gets a 403 and nothing changes: the invitation stays
 * for the person it was meant for (EA-1 S-01). Bound over Jetstream's controller in JetstreamServiceProvider, so the
 * route, its name and its middleware stay Jetstream's.
 */
class TeamInvitationController extends JetstreamTeamInvitationController
{
    /**
     * @param  int  $invitationId
     */
    public function accept(Request $request, $invitationId): RedirectResponse
    {
        $model = Jetstream::teamInvitationModel();

        $invitation = $model::whereKey($invitationId)->firstOrFail();
        $user = $request->user();

        abort_if(
            ! $user || mb_strtolower(trim((string) $user->email)) !== mb_strtolower(trim((string) $invitation->email)),
            403,
            'This invitation was sent to a different email address. Sign in with that address to accept it.',
        );

        // The person's own stored address (unique), so the member added is exactly the signed-in person.
        app(AddsTeamMembers::class)->add(
            $invitation->team->owner,
            $invitation->team,
            $user->email,
            $invitation->role
        );

        $invitation->delete();

        return redirect(config('fortify.home'))->banner(
            __('Great! You have accepted the invitation to join the :team team.', ['team' => $invitation->team->name]),
        );
    }
}
