<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\Deck;
use App\Models\DeckComment;
use App\Models\DeckReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPressDecks;
use Tests\TestCase;

/** EA-2 (D-03): "Download my data" returns the signed-in person's own rows and nobody else's personal data. */
class PersonalDataExportTest extends TestCase
{
    use BuildsPressDecks;
    use RefreshDatabase;

    public function test_it_downloads_the_persons_own_records_without_other_peoples_data_or_secrets(): void
    {
        $me = $this->pressUser();
        $other = User::factory()->withPersonalTeam()->create(['name' => 'Other Person', 'email' => 'other.person@example.test']);
        $deck = $this->pressDeck($me, $this->plainDoc(1), false);
        $deck->forceFill(['title' => 'My roadmap'])->save();
        $me->currentTeam->users()->attach($other, ['role' => 'editor']);

        DeckComment::withoutGlobalScopes()->create(['deck_id' => $deck->id, 'user_id' => $me->id, 'body' => 'my own comment']);
        DeckComment::withoutGlobalScopes()->create(['deck_id' => $deck->id, 'user_id' => $other->id, 'body' => 'someone else comment']);
        DeckReview::withoutGlobalScopes()->create(['deck_id' => $deck->id, 'requested_by' => $me->id, 'reviewer_id' => $other->id, 'status' => 'pending', 'note' => 'please look']);
        AiUsageLog::create(['user_id' => $me->id, 'action' => 'press_outline', 'provider' => 'mock', 'status' => 'success', 'prompt' => 'my brief']);
        AiUsageLog::create(['user_id' => $other->id, 'action' => 'press_outline', 'provider' => 'mock', 'status' => 'success', 'prompt' => 'their brief']);
        Deck::withoutGlobalScopes()->create(['project_id' => $deck->project_id, 'user_id' => $other->id, 'title' => 'Their deck', 'sort_order' => 1, 'w' => 1920, 'h' => 1080]);

        $res = $this->actingAs($me)->get('/user/my-data')->assertOk();

        $this->assertStringContainsString('attachment; filename="dot-press-my-data-', (string) $res->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('cache-control'));
        $json = $res->json();
        $this->assertSame($me->email, $json['profile']['email']);
        $this->assertSame(['My roadmap'], array_column($json['decks_owned'], 'title'));
        $this->assertSame(['my own comment'], array_column($json['comments'], 'body'));
        $this->assertSame('My roadmap', $json['comments'][0]['deck_title']);
        $this->assertSame('requester', $json['reviews'][0]['your_role']);
        $this->assertSame(['my brief'], array_column($json['ai_usage'], 'prompt'));
        $this->assertContains($me->currentTeam->name, array_column($json['teams'], 'name'));

        $raw = $res->getContent();
        foreach (['Other Person', 'other.person@example.test', 'someone else comment', 'their brief', 'Their deck', 'password', 'two_factor_secret', 'remember_token', $me->password] as $absent) {
            $this->assertStringNotContainsString($absent, $raw, "must not contain: {$absent}");
        }
    }

    public function test_it_needs_a_signed_in_person_and_is_throttled(): void
    {
        $this->get('/user/my-data')->assertRedirect();

        $me = $this->pressUser();
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($me)->get('/user/my-data')->assertOk();
        }
        $this->actingAs($me)->get('/user/my-data')->assertStatus(429);
    }
}
