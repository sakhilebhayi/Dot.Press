<?php

namespace App\Notifications;

use App\Models\Deck;
use App\Models\User;
use App\Services\Press\DeckLinks;
use App\Services\Press\MailText;
use App\Services\Press\PressMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/** EA-4 E-03: someone added this person to a deck. In the notification centre always; by mail unless share mail is off. */
class DeckShared extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public Deck $deck, public User $sharer, public string $role) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ! $notifiable instanceof User || $notifiable->wantsEmail('shares') ? ['mail', 'database'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return PressMail::optional(PressMail::message()
            ->subject(MailText::subject("{$this->sharer->name} shared \"{$this->deck->title}\" with you"))
            ->greeting(MailText::line('Hello '.MailText::plain($notifiable->name, 80)))
            ->line(MailText::line(MailText::plain($this->sharer->name, 80).' added you to "'.MailText::plain($this->deck->title, 120).'" as '.MailText::plain($this->roleLabel(), 20).'.'))
            ->action('Open the deck', DeckLinks::editor($this->deck)), $notifiable, 'shares');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'deck.shared',
            'deck_id' => $this->deck->id,
            'deck_title' => $this->deck->title,
            'role' => $this->role,
            'by' => ['id' => $this->sharer->id, 'name' => $this->sharer->name],
        ];
    }

    private function roleLabel(): string
    {
        return match ($this->role) {
            'editor' => 'an editor',
            'commenter' => 'a commenter',
            default => 'a viewer',
        };
    }
}
