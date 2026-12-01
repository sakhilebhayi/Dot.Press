<?php

namespace App\Console\Commands;

use App\Services\Press\Housekeeping\ChangeLogPruner;
use Illuminate\Console\Command;

/**
 * Keeps the operations log to a window (see ChangeLogPruner): rows older than the window are deleted except the
 * newest of them per deck, which becomes a `tombstone`, and stale presence rows are cleared. Runs from the scheduler;
 * while the scheduler is paused the same work runs inline (App\Services\Press\Housekeeping\InlineHousekeeping).
 */
class PruneDeckChanges extends Command
{
    public const TOMBSTONE_KEY = 'tombstone';

    protected $signature = 'press:prune-changes {--days=14 : How many days of log to keep}';

    protected $description = 'Delete operations-log rows older than the retention window and stale presence rows.';

    public function handle(ChangeLogPruner $pruner): int
    {
        $deleted = $pruner->prune(max(1, (int) $this->option('days')));

        $this->info("Pruned {$deleted} change rows.");

        return self::SUCCESS;
    }
}
