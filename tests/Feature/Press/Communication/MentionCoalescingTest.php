<?php

namespace Tests\Feature\Press\Communication;

use App\Models\User;
use App\Notifications\DeckMention;
use App\Notifications\DeckShared;
use App\Services\Press\Comments;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Press\AccessTestCase;

/**
 * R3-08: a burst of mentions by one author on one deck is one row in the notification centre (with a count and the
 * latest comment), not a row per comment. A different author, a different deck or an hour's gap starts a new row;
 * other kinds of notification are stored as before.
 */
class MentionCoalescingTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear(Comments::mentionMailKey($this->deck, $this->viewer));
    }

    private function mention(User $author, string $body, ?int $deckId = null): void
    {
        $deckId ??= $this->deck->id;
        $this->actingAs($author)->postJson("/api/decks/{$deckId}/comments", ['body' => "{$body} @[v]({$this->viewer->id})"])->assertCreated();
    }

    public function test_repeated_mentions_by_one_author_on_one_deck_fold_into_one_row_with_a_count(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->mention($this->editor, "ping {$i}");
        }

        $rows = $this->viewer->notifications()->where('type', DeckMention::class)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(8, $rows[0]->data['count']);
        $this->assertStringContainsString('ping 8', $rows[0]->data['excerpt'], 'the row points at the latest comment');
        $this->assertNull($rows[0]->read_at);

        $feed = $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk()->json();
        $this->assertSame(1, $feed['unread']);
        $this->assertSame('Edie Editor mentioned you 8 times', $feed['data'][0]['title']);
        $this->assertSame(8, $feed['data'][0]['count']);
    }

    public function test_a_read_row_comes_back_unread_and_on_top_when_mentioned_again(): void
    {
        $this->mention($this->editor, 'first');
        $this->viewer->unreadNotifications()->update(['read_at' => now()]);
        $this->travel(5)->minutes();
        $this->mention($this->editor, 'second');

        $row = $this->viewer->notifications()->sole();
        $this->assertNull($row->read_at);
        $this->assertSame(2, $row->data['count']);
        $this->assertTrue($row->created_at->greaterThan(now()->subMinute()));
    }

    public function test_another_author_another_deck_or_an_hour_later_starts_a_new_row(): void
    {
        $this->mention($this->editor, 'a');
        $this->mention($this->admin, 'b');
        $other = $this->makeDeck('team', 'Other deck');
        $this->mention($this->editor, 'c', $other->id);
        $this->assertSame(3, $this->viewer->notifications()->count());

        $this->travel(61)->minutes();
        $this->mention($this->editor, 'd');
        $this->assertSame(4, $this->viewer->notifications()->count());

        $single = $this->actingAs($this->viewer)->getJson('/api/notifications')->json('data');
        $this->assertSame('Edie Editor mentioned you', $single[0]['title']);
    }

    public function test_other_notifications_are_not_coalesced(): void
    {
        $this->viewer->notify(new DeckShared($this->deck, $this->owner, 'viewer'));
        $this->viewer->notify(new DeckShared($this->deck, $this->owner, 'viewer'));

        $this->assertSame(2, $this->viewer->notifications()->where('type', DeckShared::class)->count());
    }
}
