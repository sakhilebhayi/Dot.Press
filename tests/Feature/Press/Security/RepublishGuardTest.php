<?php

namespace Tests\Feature\Press\Security;

use App\Models\Deck;
use App\Models\DeckShare;
use App\Models\PresentSession;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Press\AccessTestCase;

/**
 * EA-1 S-03 / X-06: nobody may widen who can read a deck beyond the owner's own sharing choice, whether through a
 * public live link or a duplicate.
 */
class RepublishGuardTest extends AccessTestCase
{
    private function startLive($as, Deck $deck)
    {
        return $this->actingAs($as)->postJson('/api/decks/'.$deck->id.'/present-sessions', ['slide_index' => 0]);
    }

    public function test_a_person_given_the_deck_by_name_cannot_start_a_public_live_link(): void
    {
        foreach (['viewer', 'commenter', 'editor'] as $role) {
            $guest = $this->sharedWith($role, $this->deck, 'Guest '.$role);
            $this->startLive($guest, $this->deck)->assertForbidden();
        }

        $this->assertSame(0, PresentSession::count());
    }

    public function test_a_private_deck_can_only_be_broadcast_by_its_owner(): void
    {
        $private = $this->makeDeck('private', 'Board only');
        DeckShare::create(['deck_id' => $private->id, 'user_id' => $this->admin->id, 'role' => 'editor']);

        $this->startLive($this->admin, $private)->assertForbidden();
        $this->startLive($this->editor, $private)->assertCreated();
    }

    public function test_team_editors_may_still_broadcast_a_team_deck(): void
    {
        $this->startLive($this->editor, $this->deck)->assertCreated();
        $this->startLive($this->admin, $this->deck)->assertCreated();
    }

    public function test_a_read_only_teammate_cannot_start_a_public_live_link(): void
    {
        $this->startLive($this->viewer, $this->deck)->assertForbidden();

        $linked = $this->makeDeck('link', 'Link deck');
        $this->startLive($this->viewer, $linked)->assertForbidden();

        $this->assertSame(0, PresentSession::count());
    }

    public function test_a_read_only_teammate_still_presents_from_the_signed_in_pages(): void
    {
        $this->actingAs($this->viewer)->get('/decks/'.$this->deck->id.'/presenter')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canShare', false));
    }

    public function test_a_live_link_ends_when_its_creator_loses_editor_rights(): void
    {
        $deck = $this->makeDeck('team', 'Owner deck', $this->owner);
        $session = $this->startLive($this->editor, $deck)->assertCreated()->json();

        $this->team->users()->updateExistingPivot($this->editor->id, ['role' => 'viewer']);
        Cache::flush();
        $this->app['auth']->forgetGuards();

        $this->get('/live/'.$session['token'].'/state')->assertStatus(410);
    }

    public function test_the_presenter_page_hides_the_live_link_from_people_who_may_not_broadcast(): void
    {
        $guest = $this->sharedWith('editor');

        $this->actingAs($guest)->get('/decks/'.$this->deck->id.'/presenter')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canShare', false));

        $this->actingAs($this->editor)->get('/decks/'.$this->deck->id.'/presenter')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canShare', true));
    }

    public function test_a_live_link_ends_when_its_deck_is_made_private_to_others(): void
    {
        $deck = $this->makeDeck('team', 'Owner deck', $this->owner);
        $session = $this->startLive($this->editor, $deck)->assertCreated()->json();

        $deck->forceFill(['visibility' => 'private'])->save();
        Cache::flush();
        $this->app['auth']->forgetGuards();

        $this->get('/live/'.$session['token'].'/state')->assertStatus(410);
    }

    public function test_duplicating_a_private_deck_gives_a_private_copy(): void
    {
        $private = $this->makeDeck('private', 'Board only');

        $id = $this->actingAs($this->editor)->postJson('/api/decks/'.$private->id.'/duplicate')->assertCreated()->json('id');

        $this->assertSame('private', Deck::withoutGlobalScopes()->find($id)->visibility);
        $this->actingAs($this->admin)->getJson('/api/decks/'.$id)->assertNotFound();
    }

    public function test_a_read_only_holder_of_a_private_deck_cannot_duplicate_it(): void
    {
        $private = $this->makeDeck('private', 'Board only');
        DeckShare::create(['deck_id' => $private->id, 'user_id' => $this->admin->id, 'role' => 'viewer']);
        $commenter = $this->member('editor', 'Cora Commenter');
        DeckShare::create(['deck_id' => $private->id, 'user_id' => $commenter->id, 'role' => 'commenter']);

        $before = Deck::withoutGlobalScopes()->count();
        $this->actingAs($this->admin)->postJson('/api/decks/'.$private->id.'/duplicate')->assertForbidden();
        $this->actingAs($commenter)->postJson('/api/decks/'.$private->id.'/duplicate')->assertForbidden();
        $this->assertSame($before, Deck::withoutGlobalScopes()->count());
    }

    public function test_an_editor_of_a_private_deck_gets_a_private_copy(): void
    {
        $private = $this->makeDeck('private', 'Board only');
        DeckShare::create(['deck_id' => $private->id, 'user_id' => $this->admin->id, 'role' => 'editor']);

        $id = $this->actingAs($this->admin)->postJson('/api/decks/'.$private->id.'/duplicate')->assertCreated()->json('id');

        $this->assertSame('private', Deck::withoutGlobalScopes()->find($id)->visibility);
        $this->actingAs($this->viewer)->getJson('/api/decks/'.$id)->assertNotFound();
    }

    public function test_duplicating_a_team_deck_still_gives_a_team_copy(): void
    {
        $id = $this->actingAs($this->editor)->postJson('/api/decks/'.$this->deck->id.'/duplicate')->assertCreated()->json('id');

        $this->assertSame('team', Deck::withoutGlobalScopes()->find($id)->visibility);
    }
}
