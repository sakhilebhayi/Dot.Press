<?php

namespace App\Jobs;

use App\Models\DeckExport;
use App\Services\Press\Export\ExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Renders one deck export on the database queue. It retries once, and when it finally fails the export row says why in
 * plain words. The deck is only ever read.
 *
 * EA-4 E-04 / P-03: idempotent. A worker first claims the row atomically (one UPDATE that only matches a queued row, or a
 * running row whose worker must be dead because it started longer ago than the job may run), so a copy of the job that
 * a second worker reserves (retry_after, a duplicate dispatch) finds nothing to claim and stops. An export that is done,
 * failed or expired is never run again. WithoutOverlapping is a second guard on the same id.
 */
class RunDeckExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 280;

    public function __construct(public int $exportId)
    {
        $this->tries = (int) config('press_export.job_attempts', 2);
        $this->timeout = (int) config('press_export.job_timeout', 280);
        $this->onQueue('default');
    }

    public function backoff(): array
    {
        return [30];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('press-export:'.$this->exportId))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function handle(ExportService $service): void
    {
        if (! $this->claim()) {
            return;
        }
        $export = DeckExport::find($this->exportId);
        if ($export === null) {
            return;
        }
        $service->run($export);
        $export->refresh();
        $retryable = $this->job !== null && ! $this->job instanceof SyncJob && $this->attempts() < $this->tries;
        if ($export->status === 'failed' && $retryable) {
            // Try once more: put the row back in the waiting state first so the page shows it is not over.
            $export->forceFill(['status' => 'queued'])->save();
            $this->release(30);
        }
    }

    /**
     * Takes the export for this worker, or says another one has it. One UPDATE, so two workers can never both win: it
     * matches a queued row, or a running row older than the job's time limit plus a minute (its worker was killed).
     */
    public function claim(): bool
    {
        $staleBefore = now()->subSeconds($this->timeout + 60);

        $claimed = DeckExport::query()
            ->whereKey($this->exportId)
            ->where(function ($query) use ($staleBefore): void {
                $query->where('status', 'queued')
                    ->orWhere(fn ($running) => $running->where('status', 'running')
                        ->where(fn ($old) => $old->whereNull('started_at')->orWhere('started_at', '<', $staleBefore)));
            })
            ->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);

        return $claimed === 1;
    }

    public function failed(Throwable $e): void
    {
        $export = DeckExport::find($this->exportId);
        if ($export !== null && ! in_array($export->status, ['done', 'failed'], true)) {
            app(ExportService::class)->fail($export, $e);
        }
    }
}
