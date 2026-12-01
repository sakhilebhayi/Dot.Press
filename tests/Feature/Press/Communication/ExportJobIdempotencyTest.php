<?php

namespace Tests\Feature\Press\Communication;

use App\Jobs\QueueHeartbeat;
use App\Jobs\RunDeckExport;
use App\Models\DeckExport;
use App\Services\Press\Export\ExportService;
use App\Services\Press\Export\Pdf\FontRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPressDecks;
use Tests\TestCase;

/** EA-4 E-04 / P-03: the queue never hands a running export to a second worker, and a second copy of the job does nothing. */
class ExportJobIdempotencyTest extends TestCase
{
    use BuildsPressDecks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['press_export.font_dir' => storage_path('framework/testing/press-fonts')]);
        FontRegistry::reset();
    }

    public function test_retry_after_is_above_every_job_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        foreach ([new RunDeckExport(1), new QueueHeartbeat] as $job) {
            $timeout = (int) ($job->timeout ?? 60);
            $this->assertGreaterThanOrEqual($timeout + 30, $retryAfter, $job::class.' may outlive retry_after');
        }
    }

    public function test_only_one_worker_can_claim_a_queued_export(): void
    {
        $export = $this->export('queued');

        $this->assertTrue((new RunDeckExport($export->id))->claim());
        $this->assertFalse((new RunDeckExport($export->id))->claim(), 'a second worker claimed a running export');
        $this->assertSame('running', $export->fresh()->status);
    }

    public function test_a_second_copy_of_the_job_skips_an_export_another_worker_is_running(): void
    {
        $export = $this->export('running', ['started_at' => now()->subSeconds(30), 'attempts' => 1]);

        (new RunDeckExport($export->id))->handle(app(ExportService::class));

        $export->refresh();
        $this->assertSame('running', $export->status);
        $this->assertSame(1, $export->attempts, 'the export ran a second time');
    }

    public function test_a_running_export_whose_worker_died_is_taken_over(): void
    {
        $export = $this->export('running', ['started_at' => now()->subMinutes(10), 'attempts' => 1]);

        (new RunDeckExport($export->id))->handle(app(ExportService::class));

        $export->refresh();
        $this->assertSame('done', $export->status);
        $this->assertSame(2, $export->attempts);
    }

    public function test_done_failed_and_expired_exports_are_never_run_again(): void
    {
        foreach (['done', 'failed', 'expired'] as $status) {
            $export = $this->export($status, ['attempts' => 1]);

            (new RunDeckExport($export->id))->handle(app(ExportService::class));

            $export->refresh();
            $this->assertSame($status, $export->status);
            $this->assertSame(1, $export->attempts, "a {$status} export ran again");
        }
    }

    public function test_the_job_guards_against_overlap_on_its_export(): void
    {
        $middleware = (new RunDeckExport(7))->middleware();

        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('press-export:7', $middleware[0]->key);
    }

    /** @param  array<string, mixed>  $extra */
    private function export(string $status, array $extra = []): DeckExport
    {
        $user = $this->pressUser();
        $deck = $this->pressDeck($user, $this->plainDoc(2), false);

        return DeckExport::create(['deck_id' => $deck->id, 'user_id' => $user->id, 'format' => 'pdf', 'status' => $status, 'options' => []] + $extra);
    }
}
