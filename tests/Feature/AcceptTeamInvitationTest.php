<?php

namespace Tests\Feature;

use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * EA-1 S-01: accepting an invitation adds the signed-in person, and only when the invitation was sent to their own
 * address. Jetstream's controller added whoever held the invited address instead.
 */
class AcceptTeamInvitationTest extends TestCase
{
    use RefreshDatabase;

    private function invitation(string $email): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->currentTeam;
        $invitation = $team->teamInvitations()->create(['email' => $email, 'role' => 'editor']);

        return [$team, $invitation, URL::signedRoute('team-invitations.accept', ['invitation' => $invitation])];
    }

    public function test_accepting_an_invitation_adds_the_signed_in_user_whose_email_matches(): void
    {
        [$team, $invitation, $url] = $this->invitation('Alice@Victim.test');
        $alice = User::factory()->withPersonalTeam()->create(['email' => 'alice@victim.test']);

        $this->actingAs($alice)->get($url)->assertRedirect(config('fortify.home'));

        $this->assertTrue($alice->fresh()->belongsToTeam($team->fresh()));
        $this->assertSame('editor', $alice->fresh()->teamRole($team->fresh())->key);
        $this->assertNull(TeamInvitation::find($invitation->id));
    }

    public function test_someone_signed_in_with_another_address_is_refused_and_nothing_changes(): void
    {
        [$team, $invitation, $url] = $this->invitation('alice@victim.test');
        // Mallory holds the invited address on another account; Bob clicks the link while signed in as himself.
        $mallory = User::factory()->withPersonalTeam()->create(['email' => 'mallory@example.test']);
        $holder = User::factory()->withPersonalTeam()->create(['email' => 'alice@victim.test']);

        $this->actingAs($mallory)->get($url)->assertForbidden();

        $this->assertFalse($mallory->fresh()->belongsToTeam($team->fresh()));
        $this->assertFalse($holder->fresh()->belongsToTeam($team->fresh()));
        $this->assertNotNull(TeamInvitation::find($invitation->id), 'the invitation stays for the person it was meant for');
    }

    public function test_the_route_still_needs_a_valid_signature(): void
    {
        [, $invitation] = $this->invitation('alice@victim.test');
        $alice = User::factory()->withPersonalTeam()->create(['email' => 'alice@victim.test']);

        $this->actingAs($alice)->get('/team-invitations/'.$invitation->id)->assertForbidden();
        $this->assertNotNull(TeamInvitation::find($invitation->id));
    }
}
