<?php

namespace Tests\Feature\Press;

use App\Models\AiUsageLog;
use App\Models\Deck;
use App\Models\DeckChange;
use App\Models\DeckExport;
use App\Models\User;
use App\Services\Press\Housekeeping\ExportPruner;
use App\Services\Press\Housekeeping\InlineHousekeeping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\BuildsPressDecks;
use Tests\TestCase;

/**
 * EA-2: while the owner's cron order pauses the scheduler's retention jobs, the retention runs after the response of a
 * signed-in request, at most once an hour (App\Services\Press\Housekeeping\InlineHousekeeping).
 */
class InlineHousekeepingTest extends TestCase
{
    use BuildsPressDecks;
    use RefreshDatabase;

    private User $user;

    private Deck $deck;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['dot_cron.essential_only' => true, 'press.inline_housekeeping' => true]);
        $this->user = $this->pressUser();
        $this->deck = $this->pressDeck($this->user, $this->plainDoc(1), false);
    }

    private function expiredExport(string $name = 'a'): DeckExport
    {
        $path = "press/exports/{$name}.pdf";
        Storage::disk('local')->put($path, '%PDF-1.4 test');

        return DeckExport::create([
            'deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'format' => 'pdf', 'status' => 'done', 'options' => [],
            'disk' => 'local', 'path' => $path, 'size' => 13, 'expires_at' => now()->subMinute(),
        ]);
    }

    private function signedInRequest(): void
    {
        $this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/exports")->assertOk();
    }

    public function test_a_signed_in_request_removes_expired_exports_fails_stuck_ones_prunes_the_log_and_blanks_old_ai_texts(): void
    {
        $export = $this->expiredExport();
        $stuck = DeckExport::create(['deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'format' => 'pdf', 'status' => 'running', 'options' => []]);
        DeckExport::whereKey($stuck->id)->update(['updated_at' => now()->subHours(2)]);

        $old = [];
        foreach (['o1', 'o2'] as $key) {
            $old[] = DeckChange::query()->insertGetId(['deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'client' => 'c', 'key' => $key, 'ops' => '[]', 'created_at' => now()->subDays(20)]);
        }
        $recent = DeckChange::query()->insertGetId(['deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'client' => 'c', 'key' => 'r1', 'ops' => '[]', 'created_at' => now()]);

        $oldAi = AiUsageLog::create(['user_id' => $this->user->id, 'action' => 'press_outline', 'provider' => 'mock', 'status' => 'success', 'prompt' => 'old private brief', 'response' => 'old answer', 'input_tokens' => 12]);
        AiUsageLog::withoutGlobalScopes()->whereKey($oldAi->id)->update(['created_at' => now()->subDays(91)]);
        $newAi = AiUsageLog::create(['user_id' => $this->user->id, 'action' => 'press_outline', 'provider' => 'mock', 'status' => 'success', 'prompt' => 'recent brief', 'response' => 'recent answer']);

        $this->signedInRequest();

        $this->assertFalse(Storage::disk('local')->exists('press/exports/a.pdf'));
        $this->assertSame('expired', $export->fresh()->status);
        $this->assertSame('failed', $stuck->fresh()->status);

        $this->assertNull(DeckChange::find($old[0]));
        $this->assertSame('tombstone', DeckChange::find($old[1])->key);
        $this->assertNotNull(DeckChange::find($recent));

        $oldAi = AiUsageLog::withoutGlobalScopes()->find($oldAi->id);
        $this->assertNull($oldAi->prompt);
        $this->assertNull($oldAi->response);
        $this->assertSame(12, (int) $oldAi->input_tokens, 'counts are kept for quota and billing');
        $this->assertSame('recent brief', AiUsageLog::withoutGlobalScopes()->find($newAi->id)->prompt);
    }

    public function test_it_runs_at_most_once_an_hour(): void
    {
        $this->expiredExport('first');
        $this->signedInRequest();
        $this->assertFalse(Storage::disk('local')->exists('press/exports/first.pdf'));

        $this->expiredExport('second');
        $this->travel(30)->minutes();
        $this->signedInRequest();
        $this->assertTrue(Storage::disk('local')->exists('press/exports/second.pdf'), 'a second run inside the hour');

        $this->travel(31)->minutes();
        $this->signedInRequest();
        $this->assertFalse(Storage::disk('local')->exists('press/exports/second.pdf'));
    }

    public function test_it_does_nothing_when_switched_off(): void
    {
        config(['press.inline_housekeeping' => false]);
        $this->expiredExport();

        $this->signedInRequest();

        $this->assertTrue(Storage::disk('local')->exists('press/exports/a.pdf'));
        $this->assertFalse(app(InlineHousekeeping::class)->runIfDue());
    }

    public function test_it_does_nothing_when_the_scheduler_runs_the_jobs(): void
    {
        config(['dot_cron.essential_only' => false]);
        $this->expiredExport();

        $this->signedInRequest();

        $this->assertTrue(Storage::disk('local')->exists('press/exports/a.pdf'));
    }

    public function test_signed_out_requests_do_not_run_it(): void
    {
        $this->expiredExport();

        $this->get('/')->assertSuccessful();
        $this->getJson('/api/exports/1')->assertUnauthorized();

        $this->assertTrue(Storage::disk('local')->exists('press/exports/a.pdf'));
    }

    public function test_a_failure_inside_it_never_breaks_the_response_and_the_other_steps_still_run(): void
    {
        $this->app->instance(ExportPruner::class, new class extends ExportPruner
        {
            public function prune(): array
            {
                throw new RuntimeException('disk on fire');
            }
        });
        $ai = AiUsageLog::create(['user_id' => $this->user->id, 'action' => 'press_outline', 'provider' => 'mock', 'status' => 'success', 'prompt' => 'old brief']);
        AiUsageLog::withoutGlobalScopes()->whereKey($ai->id)->update(['created_at' => now()->subDays(100)]);

        $this->actingAs($this->user)->getJson("/api/decks/{$this->deck->id}/exports")->assertOk()->assertJsonStructure(['data']);

        $this->assertNull(AiUsageLog::withoutGlobalScopes()->find($ai->id)->prompt);
    }

    public function test_an_export_stuck_for_over_an_hour_reads_as_failed(): void
    {
        $stuck = DeckExport::create(['deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'format' => 'pdf', 'status' => 'queued', 'options' => []]);
        $fresh = DeckExport::create(['deck_id' => $this->deck->id, 'user_id' => $this->user->id, 'format' => 'pdf', 'status' => 'running', 'options' => []]);
        DeckExport::whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(61)]);
        config(['press.inline_housekeeping' => false]);

        $this->actingAs($this->user)->getJson("/api/exports/{$stuck->id}")->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error', ExportPruner::STUCK_MESSAGE);
        $this->actingAs($this->user)->getJson("/api/exports/{$fresh->id}")->assertOk()->assertJsonPath('status', 'running');
        $this->assertSame('queued', $stuck->fresh()->status, 'reading changes nothing');
    }
}
