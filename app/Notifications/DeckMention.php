<?php

namespace App\Notifications;

use App\Models\Deck;
use App\Models\DeckComment;
use App\Models\User;
use App\Notifications\Channels\CoalescesInDatabase;
use App\Services\Press\DeckLinks;
use App\Services\Press\MailText;
use App\Services\Press\PressMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class DeckMention extends Notification implements CoalescesInDatabase, ShouldQueue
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
            ->action('Open the comment', DeckLinks::editor($this->deck, $this->comment->slide_id, $this->threadId())), $notifiable, 'mentions');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'deck.mention',
            'deck_id' => $this->deck->id,
            'deck_title' => $this->deck->title,
            'comment_id' => $this->comment->id,
            'thread_id' => $this->threadId(),
            'slide_id' => $this->comment->slide_id,
            'by' => ['id' => $this->author->id, 'name' => $this->author->name],
            'excerpt' => $this->excerpt(),
            'count' => 1,
        ];
    }

    private function excerpt(): string
    {
        $plain = preg_replace('/@\[([^\]]*)\]\(\d+\)/u', '@$1', $this->comment->body) ?? '';

        return Str::limit($plain, 200);
    }

    /**
     * R3-08: mentions by the same author on the same deck within an hour are one row in the notification centre, which
     * counts them and points at the latest comment. (Mail keeps its own cap, E-06.)
     *
     * @return array<string, int>
     */
    public function coalesceKey(object $notifiable): array
    {
        return ['deck_id' => (int) $this->deck->id, 'by->id' => (int) $this->author->id];
    }

    public function coalesceWindowSeconds(): int
    {
        return 3600;
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    public function coalesce(array $old, array $new): array
    {
        $count = is_numeric($old['count'] ?? null) ? max(1, (int) $old['count']) : 1;

        return [...$new, 'count' => $count + 1];
    }

    /** The thread the comment sits in (a reply opens its parent's thread), for the editor's comment deep link (R3-09). */
    private function threadId(): int
    {
        return (int) ($this->comment->parent_id ?: $this->comment->id);
    }
}
