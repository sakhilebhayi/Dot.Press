<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Services\Ai\AiQuota;
use App\Services\Press\Housekeeping\AiLogRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPressDecks;
use Tests\TestCase;

/**
 * EA-2 (X-12): the daily AI quota is reserved atomically before the model is called, so two concurrent calls at
 * remaining == cost cannot both be admitted. Concurrency is simulated by holding the first call's reservation.
 */
class AiQuotaTest extends TestCase
{
    use BuildsPressDecks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.provider' => 'mock', 'ai.limits.daily_quota' => 3, 'ai.limits.per_minute' => 100]);
    }

    private function spend(int $userId, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            AiUsageLog::create(['user_id' => $userId, 'action' => 'generate_slide', 'provider' => 'mock', 'status' => 'success']);
        }
    }

    public function test_at_remaining_equal_to_cost_only_one_of_two_reservations_is_admitted(): void
    {
        $user = $this->pressUser();
        $this->spend($user->id, 2);

        $first = AiQuota::reserve($user, 1, 'generate_slide');
        $second = AiQuota::reserve($user, 1, 'generate_slide');

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(0, AiQuota::remaining($user->id));

        // Giving the unused unit back makes it available again.
        AiQuota::release($first);
        $this->assertSame(1, AiQuota::remaining($user->id));
        $this->assertNotNull(AiQuota::reserve($user, 1, 'generate_slide'));
    }

    public function test_a_second_request_is_refused_while_the_first_holds_the_last_unit_and_never_reaches_the_generator(): void
    {
        $user = $this->pressUser();
        $deck = $this->pressDeck($user, $this->plainDoc(1), false);
        $this->spend($user->id, 2);
        $slides = $deck->slides()->count();

        // The first call has reserved the last unit and is waiting for the model.
        $held = AiQuota::reserve($user, 1, 'generate_slide', ['deck_id' => $deck->id]);
        $this->assertNotNull($held);

        $this->actingAs($user)->postJson("/api/ai/decks/{$deck->id}/generate-slide", ['prompt' => 'Quarterly roadmap'])->assertStatus(429);
        $this->actingAs($user)->postJson('/api/ai/outline', ['brief' => 'A short pitch'])->assertOk(); // local rules, no model
        $this->assertSame($slides, $deck->slides()->count(), 'the refused call added nothing');

        AiQuota::release($held);
        $this->actingAs($user)->postJson("/api/ai/decks/{$deck->id}/generate-slide", ['prompt' => 'Quarterly roadmap'])->assertCreated();
        $this->assertSame($slides + 1, $deck->slides()->count());
    }

    public function test_a_call_fills_its_reservation_and_gives_back_what_it_did_not_use(): void
    {
        config(['ai.limits.daily_quota' => 20]);
        $user = $this->pressUser();
        $deck = $this->pressDeck($user, $this->plainDoc(1), false);

        $this->actingAs($user)->postJson("/api/ai/decks/{$deck->id}/generate-slide", ['prompt' => 'Roadmap'])->assertCreated();
        $this->assertSame(1, AiUsageLog::withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame(0, AiUsageLog::withoutGlobalScopes()->where('status', AiQuota::PENDING)->count());

        // A validation error after the reservation gives the unit back.
        $this->actingAs($user)->postJson("/api/ai/decks/{$deck->id}/generate-slide", ['prompt' => ''])->assertStatus(422);
        $this->assertSame(1, AiUsageLog::withoutGlobalScopes()->where('user_id', $user->id)->count());
    }

    public function test_reservations_left_pending_by_a_dead_request_are_removed_after_an_hour(): void
    {
        $user = $this->pressUser();
        $stale = AiQuota::reserve($user, 2, 'generate_deck');
        AiUsageLog::withoutGlobalScopes()->where('status', AiQuota::PENDING)->update(['created_at' => now()->subMinutes(61)]);
        $this->assertNotNull($stale);
        $fresh = AiQuota::reserve($user, 1, 'generate_slide');

        app(AiLogRetention::class)->prune();

        $this->assertSame(1, AiUsageLog::withoutGlobalScopes()->where('status', AiQuota::PENDING)->count());
        $this->assertNotNull($fresh);
    }
}
