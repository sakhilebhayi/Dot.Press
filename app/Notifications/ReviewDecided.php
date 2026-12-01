<?php

namespace App\Notifications;

use App\Models\Deck;
use App\Models\DeckReview;
use App\Models\User;
use App\Services\Press\DeckLinks;
use App\Services\Press\MailText;
use App\Services\Press\PressMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class ReviewDecided extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public Deck $deck, public DeckReview $review, public User $reviewer) {}

    /**
     * Always in the notification centre; by mail unless the person switched review mail off (EA-4 E-03).
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ! $notifiable instanceof User || $notifiable->wantsEmail('reviews') ? ['mail', 'database'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $verdict = $this->review->status === 'approved' ? 'approved' : 'asked for changes to';

        $mail = PressMail::message()
            ->subject(MailText::subject("{$this->reviewer->name} {$verdict} \"{$this->deck->title}\""))
            ->greeting(MailText::line('Hello '.MailText::plain($notifiable->name, 80)))
            ->line(MailText::line(MailText::plain($this->reviewer->name, 80)." {$verdict} \"".MailText::plain($this->deck->title, 120).'".'));

        if ($this->review->decision_note) {
            $mail->line(MailText::line('"'.MailText::plain($this->review->decision_note, 2000).'"'));
        }

        return PressMail::optional($mail->action('Open the deck', DeckLinks::editor($this->deck)), $notifiable, 'reviews');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'review.decided',
            'deck_id' => $this->deck->id,
            'deck_title' => $this->deck->title,
            'review_id' => $this->review->id,
            'decision' => $this->review->status,
            'by' => ['id' => $this->reviewer->id, 'name' => $this->reviewer->name],
            'note' => $this->review->decision_note,
        ];
    }
}
