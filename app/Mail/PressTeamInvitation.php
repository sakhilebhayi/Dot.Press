<?php

namespace App\Mail;

use App\Models\TeamInvitation as PressInvitation;
use App\Services\Press\MailText;
use Laravel\Jetstream\Mail\TeamInvitation;

/**
 * R3-12: Jetstream's invitation with a subject people can recognise: "Join {team} on Dot.Press" instead of the generic
 * "Team Invitation". The team name is a member's text, so it goes through MailText::subject (one line, no header
 * injection); a subject is plain text, never Markdown or HTML, so it is not escaped (R3-02).
 */
class PressTeamInvitation extends TeamInvitation
{
    public function __construct(private readonly PressInvitation $pressInvitation)
    {
        parent::__construct($pressInvitation);
    }

    /** @return $this */
    public function build()
    {
        parent::build();

        return $this->subject(MailText::subject(__('Join :team on :product', [
            'team' => (string) $this->pressInvitation->team?->name,
            'product' => (string) config('mail.brand', 'Dot.Press'),
        ])));
    }
}
