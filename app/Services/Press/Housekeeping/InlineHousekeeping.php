<?php

namespace App\Services\Press\Housekeeping;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EA-2 (O-02, D-01, X-02, X-12). Owner order 2026-11-27 pauses every scheduled job that does not send mail
 * (config/dot_cron.php, App\Support\EssentialCron), so the retention promised in the privacy policy would never run.
 * Instead of adding those jobs to the essential list, the retention runs here, after the response of a signed-in
 * request has been sent, at most once an hour across the whole app:
 *
 *   - expired export files and stuck exports (ExportPruner, the logic of press:exports-prune);
 *   - the 14-day operations log (ChangeLogPruner, the logic of press:prune-changes);
 *   - prompt and answer texts of AI usage rows older than 90 days (AiLogRetention).
 *
 * It does nothing when `press.inline_housekeeping` is off, or when essential-only is off (the scheduler then runs
 * the same work). A cheap cache read skips it on almost every request; a cache lock that is never released, and so
 * lasts its hour, makes sure only one request runs it. It never throws: a failure is reported and the request is
 * already answered.
 */
final class InlineHousekeeping
{
    public const LOCK = 'press:inline-housekeeping';

    public const LAST_RUN = 'press:inline-housekeeping:last-run';

    public const INTERVAL_SECONDS = 3600;

    public function __construct(
        private readonly ExportPruner $exports,
        private readonly ChangeLogPruner $changes,
        private readonly AiLogRetention $ai,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('press.inline_housekeeping', true) && (bool) config('dot_cron.essential_only', true);
    }

    /** Runs the housekeeping when it is enabled and due. True when this call ran it. */
    public function runIfDue(): bool
    {
        if (! self::enabled()) {
            return false;
        }

        try {
            if (Cache::get(self::LAST_RUN) !== null) {
                return false;
            }
            if (! Cache::lock(self::LOCK, self::INTERVAL_SECONDS)->get()) {
                return false;
            }
            Cache::put(self::LAST_RUN, now()->toIso8601String(), self::INTERVAL_SECONDS);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        $this->step('exports', fn () => $this->exports->prune());
        $this->step('changes', fn () => $this->changes->prune(14));
        $this->step('ai-texts', fn () => $this->ai->prune());

        return true;
    }

    /** One step; a failure is reported and does not stop the others. */
    private function step(string $name, callable $work): void
    {
        try {
            $result = $work();
            Log::debug('press inline housekeeping: '.$name, is_array($result) ? $result : ['count' => $result]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
