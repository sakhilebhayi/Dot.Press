<?php

namespace Tests\Feature\Press\Communication;

use App\Mail\PressTeamInvitation;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Press\AccessTestCase;

/** R3-12: the invitation names the team and the product in its subject, as typed, on one line. */
class TeamInvitationSubjectTest extends AccessTestCase
{
    public function test_the_subject_names_the_team_and_the_product_unescaped(): void
    {
        $this->team->forceFill(['name' => 'O\'Brien & Sons "R&D" <x>'])->save();
        $invitation = $this->team->teamInvitations()->create(['email' => 'invitee@example.test', 'role' => 'editor']);

        $mail = new PressTeamInvitation($invitation);
        $mail->assertHasSubject('Join O\'Brien & Sons "R&D" <x> on Dot.Press');
        $mail->assertSeeInText('You have been invited to join O\'Brien & Sons "R&D" <x> on Dot.Press.', false);
    }

    public function test_a_line_break_in_the_team_name_cannot_reach_the_header(): void
    {
        $this->team->forceFill(['name' => "Ops\r\nBcc: victim@example.test"])->save();
        $invitation = $this->team->teamInvitations()->create(['email' => 'invitee@example.test', 'role' => 'editor']);

        $mail = new PressTeamInvitation($invitation);
        $mail->assertHasSubject('Join Ops Bcc: victim@example.test on Dot.Press');
    }

    public function test_inviting_someone_queues_the_press_invitation(): void
    {
        Mail::fake();
        $this->actingAs($this->owner)->post('/teams/'.$this->team->id.'/members', ['email' => 'new@example.test', 'role' => 'editor']);

        Mail::assertQueued(PressTeamInvitation::class, fn (PressTeamInvitation $m) => $m->hasTo('new@example.test'));
    }
}
