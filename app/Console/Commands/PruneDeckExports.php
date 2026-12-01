<?php

namespace App\Console\Commands;

use App\Services\Press\Housekeeping\ExportPruner;
use Illuminate\Console\Command;

/**
 * Deletes export files once they are older than their expiry (24 hours by default), marks the rows expired, fails rows
 * stuck in the queue for more than an hour and removes old history. Runs from the scheduler; while the scheduler is
 * paused the same work runs inline (App\Services\Press\Housekeeping\InlineHousekeeping).
 */
class PruneDeckExports extends Command
{
    protected $signature = 'press:exports-prune';

    protected $description = 'Delete expired Dot.Press export files and tidy the export history';

    public function handle(ExportPruner $pruner): int
    {
        $r = $pruner->prune();

        $this->info("Deleted {$r['files']} expired export files, failed {$r['stuck']} stuck exports, removed {$r['old']} old rows and {$r['orphans']} stray files.");

        return self::SUCCESS;
    }
}
