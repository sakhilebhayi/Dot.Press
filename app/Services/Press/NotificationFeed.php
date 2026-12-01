<?php

namespace App\Services\Press;

use App\Models\Deck;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * EA-4 E-02: the signed-in person's notifications as the header's notification centre shows them. Each row gets a
 * plain sentence, the deck, the time and a link to the right place. The link is worked out now, not stored: it only
 * exists while the person can still open the deck (the access scope decides), so an old notification never points at
 * a deck they lost access to.
 */
final class NotificationFeed
{
    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @return list<array<string, mixed>>
     */
    public static function present(User $user, Collection $rows): array
    {
        $deckIds = $rows->map(fn (DatabaseNotification $n) => (int) ($n->data['deck_id'] ?? 0))->filter()->unique()->values()->all();
        // Under the access scope (the signed-in user): a deck they can no longer see is simply not found.
        $decks = $deckIds === [] ? collect() : Deck::query()->whereIn('id', $deckIds)->whereNull('archived_at')->get(['id', 'title'])->keyBy('id');

        return $rows->map(function (DatabaseNotification $n) use ($decks): array {
            $data = $n->data;
            $deck = $decks->get((int) ($data['deck_id'] ?? 0));
            $slideId = isset($data['slide_id']) && is_numeric($data['slide_id']) ? (int) $data['slide_id'] : null;
            $threadId = $data['thread_id'] ?? $data['comment_id'] ?? null;
            $threadId = is_numeric($threadId) ? (int) $threadId : null;

            return [
                'id' => $n->id,
                'kind' => (string) ($data['kind'] ?? 'other'),
                'title' => self::title($data),
                'excerpt' => isset($data['excerpt']) ? (string) $data['excerpt'] : null,
                'count' => max(1, (int) ($data['count'] ?? 1)),
                'deck' => [
                    'id' => (int) ($data['deck_id'] ?? 0) ?: null,
                    'title' => $deck !== null ? (string) $deck->title : (string) ($data['deck_title'] ?? ''),
                ],
                'url' => $deck instanceof Deck ? DeckLinks::editorPath($deck, $slideId, $threadId) : null,
                'read' => $n->read_at !== null,
                'created_at' => optional($n->created_at)->toIso8601String(),
            ];
        })->values()->all();
    }

    /** @param  array<string, mixed>  $data */
    public static function title(array $data): string
    {
        $by = trim((string) ($data['by']['name'] ?? '')) ?: 'Someone';
        $count = is_numeric($data['count'] ?? null) ? (int) $data['count'] : 1;

        return match ($data['kind'] ?? null) {
            'deck.mention' => $count > 1 ? "{$by} mentioned you {$count} times" : "{$by} mentioned you",
            'review.requested' => "{$by} asked you to review",
            'review.decided' => ($data['decision'] ?? null) === 'approved' ? "{$by} approved" : "{$by} asked for changes",
            'deck.shared' => "{$by} shared a deck with you",
            default => 'Update',
        };
    }

    public static function unread(User $user): int
    {
        return $user->unreadNotifications()->count();
    }
}
