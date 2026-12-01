<?php

namespace App\Services\Press\Housekeeping;

use App\Models\DeckExport;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Export retention, shared by `press:exports-prune` (the scheduler) and InlineHousekeeping (while the scheduler is
 * paused): deletes export files once they are past their expiry (24 hours by default) and marks the rows expired,
 * fails rows stuck in the queue for more than an hour, removes old history and sweeps files that no row points at.
 *
 * Files are deleted outside any transaction; each UPDATE/DELETE is one short statement (SQLite has one writer, so a
 * long write transaction would hold every editor's save).
 */
class ExportPruner
{
    /** An export still queued or running after this many minutes is treated as failed. */
    public const STUCK_AFTER_MINUTES = 60;

    public const STUCK_MESSAGE = 'The export did not finish in time. Try again.';

    /** @return array{files: int, stuck: int, old: int, orphans: int} */
    public function prune(): array
    {
        $files = 0;
        // Files are removed one by one (they are files), but the rows are marked in one statement per batch: marking each
        // row on its own was 50,000 UPDATE statements and 6.6 seconds for 100,000 rows.
        DeckExport::query()->where('status', 'done')->where('expires_at', '<', now())->orderBy('id')->chunkById(500, function ($rows) use (&$files): void {
            foreach ($rows as $row) {
                $files += self::deleteFile($row) ? 1 : 0;
            }
            DeckExport::query()->whereIn('id', $rows->modelKeys())->update(['status' => 'expired', 'path' => null, 'updated_at' => now()]);
        });

        $stuck = DeckExport::query()->whereIn('status', ['queued', 'running'])->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))->update([
            'status' => 'failed', 'error' => self::STUCK_MESSAGE, 'finished_at' => now(),
        ]);

        $old = DeckExport::query()->whereIn('status', ['expired', 'failed'])->where('updated_at', '<', now()->subDays(7))->delete();

        // Files with no row (a crash between writing and recording) after two days.
        $orphans = 0;
        $disk = Storage::disk((string) config('press_export.export_disk', 'local'));
        $dir = trim((string) config('press_export.export_dir', 'press/exports'), '/');
        try {
            $known = DeckExport::query()->whereNotNull('path')->pluck('path')->flip();
            foreach ($disk->files($dir) as $f) {
                if (! isset($known[$f]) && $disk->lastModified($f) < now()->subDays(2)->getTimestamp()) {
                    $disk->delete($f);
                    $orphans++;
                }
            }
        } catch (Throwable) {
            // an unreadable directory is not a reason to fail the run
        }

        return ['files' => $files, 'stuck' => $stuck, 'old' => $old, 'orphans' => $orphans];
    }

    /** True when an export is queued or running but nothing has moved it for longer than STUCK_AFTER_MINUTES. */
    public static function isStuck(DeckExport $export): bool
    {
        return in_array($export->status, ['queued', 'running'], true)
            && $export->updated_at !== null
            && $export->updated_at->lt(now()->subMinutes(self::STUCK_AFTER_MINUTES));
    }

    public static function deleteFile(DeckExport $row): bool
    {
        if ($row->path === null || $row->path === '') {
            return false;
        }
        try {
            return Storage::disk($row->disk ?: (string) config('press_export.export_disk', 'local'))->delete($row->path);
        } catch (Throwable) {
            return false;
        }
    }
}
