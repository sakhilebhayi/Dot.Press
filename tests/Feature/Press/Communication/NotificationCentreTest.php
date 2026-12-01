<?php

namespace Tests\Feature\Press\Communication;

use App\Models\DeckReview;
use App\Notifications\DeckMention;
use App\Notifications\DeckShared;
use App\Notifications\ReviewRequested;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Press\AccessTestCase;

/** EA-4 E-02: the notification centre reads, marks and links only the signed-in person's own notifications. */
class NotificationCentreTest extends AccessTestCase
{
    public function test_the_list_shows_title_deck_time_and_a_link_to_the_right_place(): void
    {
        $comment = $this->deck->comments()->create(['user_id' => $this->editor->id, 'body' => 'Look @[Vera]('.$this->viewer->id.')', 'slide_id' => $this->slide->id]);
        $this->viewer->notify(new DeckMention($this->deck, $comment, $this->editor, false));
        $review = DeckReview::create(['deck_id' => $this->deck->id, 'requested_by' => $this->editor->id, 'reviewer_id' => $this->viewer->id, 'status' => 'pending', 'round' => 1]);
        $this->viewer->notify(new ReviewRequested($this->deck, $review, $this->editor));

        $res = $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk();

        $res->assertJsonPath('unread', 2)->assertJsonPath('total', 2)->assertJsonCount(2, 'data');
        $rows = collect($res->json('data'))->keyBy('kind');
        $mention = $rows['deck.mention'];
        $this->assertSame('Edie Editor mentioned you', $mention['title']);
        $this->assertSame('Quarterly deck', $mention['deck']['title']);
        $this->assertSame('/decks/'.$this->deck->id.'?slide='.$this->slide->id.'&comment='.$comment->id, $mention['url']); // R3-09: and the thread
        $this->assertFalse($mention['read']);
        $this->assertNotNull($mention['created_at']);
        $this->assertSame('Edie Editor asked you to review', $rows['review.requested']['title']);
        $this->assertSame('/decks/'.$this->deck->id, $rows['review.requested']['url']);

        $this->actingAs($this->viewer)->get($mention['url'])->assertOk();
    }

    public function test_a_deck_the_person_can_no_longer_open_has_no_link(): void
    {
        $private = $this->makeDeck('private', 'Secret plan', $this->owner);
        $this->viewer->notify(new DeckShared($private, $this->owner, 'viewer'));

        $row = $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk()->json('data.0');

        $this->assertNull($row['url']);
        $this->assertSame('Secret plan', $row['deck']['title']);
    }

    public function test_the_list_is_paginated_and_newest_first(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->travel(1)->minutes();
            $this->viewer->notify(new DeckShared($this->makeDeck('team', "Deck {$i}"), $this->owner, 'viewer'));
        }

        $this->actingAs($this->viewer)->getJson('/api/notifications?per_page=2')->assertOk()
            ->assertJsonPath('last_page', 2)->assertJsonCount(2, 'data')->assertJsonPath('data.0.deck.title', 'Deck 3');
        $this->actingAs($this->viewer)->getJson('/api/notifications?per_page=2&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.deck.title', 'Deck 1');
        $this->actingAs($this->viewer)->getJson('/api/notifications?per_page=500')->assertStatus(422);
    }

    public function test_reading_one_and_all_keeps_the_unread_count_right(): void
    {
        $this->viewer->notify(new DeckShared($this->deck, $this->owner, 'viewer'));
        $this->viewer->notify(new DeckShared($this->makeDeck('team', 'Two'), $this->owner, 'viewer'));
        $this->viewer->notify(new DeckShared($this->makeDeck('team', 'Three'), $this->owner, 'viewer'));
        $this->admin->notify(new DeckShared($this->deck, $this->owner, 'viewer'));
        $first = $this->viewer->notifications()->first();

        $this->actingAs($this->viewer)->getJson('/api/notifications/count')->assertOk()->assertExactJson(['unread' => 3]);
        $this->actingAs($this->viewer)->postJson("/api/notifications/{$first->id}/read")->assertOk()->assertExactJson(['unread' => 2]);
        $this->actingAs($this->viewer)->postJson("/api/notifications/{$first->id}/read")->assertOk()->assertExactJson(['unread' => 2]);
        $this->actingAs($this->viewer)->get('/dashboard')->assertInertia(fn ($page) => $page->where('notifications.unread', 2));

        $this->actingAs($this->viewer)->postJson('/api/notifications/read-all')->assertOk()->assertExactJson(['unread' => 0]);
        $this->assertSame(0, $this->viewer->unreadNotifications()->count());
        $this->assertSame(1, $this->admin->unreadNotifications()->count(), 'mark all read touched another person');
    }

    public function test_another_persons_notification_cannot_be_read_or_marked(): void
    {
        $this->admin->notify(new DeckShared($this->deck, $this->owner, 'viewer'));
        $theirs = $this->admin->notifications()->first();

        $this->actingAs($this->viewer)->postJson("/api/notifications/{$theirs->id}/read")->assertNotFound();
        $this->assertNull($theirs->fresh()->read_at);
        $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('unread', 0);
        $this->actingAs($this->viewer)->postJson('/api/notifications/not-a-uuid/read')->assertNotFound();
    }

    public function test_guests_get_nothing(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->postJson('/api/notifications/read-all')->assertUnauthorized();
    }

    public function test_every_notification_route_is_throttled(): void
    {
        foreach (['api.notifications.index', 'api.notifications.count', 'api.notifications.read', 'api.notifications.read-all'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [];
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')), $name);
        }
    }
}
