<?php

namespace App\Notifications;

use App\Models\Deck;
use App\Models\DeckComment;
use App\Models\User;
use App\Services\Press\DeckLinks;
use App\Services\Press\MailText;
use App\Services\Press\PressMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class DeckMention extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /** @param  bool  $mailAllowed  false once the recipient has had their share of mention mail for this deck (E-06) */
    public function __construct(public Deck $deck, public DeckComment $comment, public User $author, public bool $mailAllowed = true) {}

    /**
     * Always in the notification centre; by mail only when the person keeps comment and mention mail on (E-03) and the
     * per-deck cap has room (E-06).
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $mail = $this->mailAllowed && (! $notifiable instanceof User || $notifiable->wantsEmail('mentions'));

        return $mail ? ['mail', 'database'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return PressMail::optional(PressMail::message()
            ->subject(MailText::subject("{$this->author->name} mentioned you in \"{$this->deck->title}\""))
            ->greeting(MailText::line('Hello '.MailText::plain($notifiable->name, 80)))
            ->line(MailText::line(MailText::plain($this->author->name, 80).' mentioned you in a comment on "'.MailText::plain($this->deck->title, 120).'".'))
            ->line(MailText::line('"'.MailText::plain($this->excerpt()).'"'))
            ->action('Open the deck', DeckLinks::editor($this->deck, $this->comment->slide_id)));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'deck.mention',
            'deck_id' => $this->deck->id,
            'deck_title' => $this->deck->title,
            'comment_id' => $this->comment->id,
            'slide_id' => $this->comment->slide_id,
            'by' => ['id' => $this->author->id, 'name' => $this->author->name],
            'excerpt' => $this->excerpt(),
        ];
    }

    private function excerpt(): string
    {
        $plain = preg_replace('/@\[([^\]]*)\]\(\d+\)/u', '@$1', $this->comment->body) ?? '';

        return Str::limit($plain, 200);
    }
}
