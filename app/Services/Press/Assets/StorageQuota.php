<?php

namespace App\Services\Press\Assets;

use App\Models\Project;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * EA-5, X-03: how much a team may store, checked before a file is written.
 *
 * Per-file limits (AssetLimits) alone let one account fill the disk with distinct 200 MB videos, and on the shared host
 * a full disk stops every app on it, SQLite databases included. So every upload, import picture and poster frame is
 * checked against:
 *  - the team's budget: the sum of `assets.size` over the team's projects, one aggregate query answered from the
 *    (project_id, size) index; config press_perf.team_storage_quota_mb (PRESS_TEAM_STORAGE_QUOTA_MB, 0 = no limit);
 *  - the free space left on the upload disk (local disks only): press_perf.min_free_disk_mb.
 *
 * `size` is the stored original. Web copies and thumbnails come on top; they are a fraction of the original for any
 * file large enough to matter. Two uploads that pass the check at the same moment can each go over by one file; the
 * check is a budget, not an accounting ledger, and keeps no lock for it.
 */
final class StorageQuota
{
    public static function quotaBytes(): int
    {
        return max(0, (int) config('press_perf.team_storage_quota_mb', 5120)) * 1048576;
    }

    public static function usedBytes(?int $teamId, ?int $projectId = null): int
    {
        $query = DB::table('assets');
        $teamId !== null
            ? $query->whereIn('project_id', DB::table('projects')->where('team_id', $teamId)->select('id'))
            : $query->where('project_id', (int) $projectId);

        return (int) $query->sum('size');
    }

    public static function usedByTeam(Team $team): int
    {
        return self::usedBytes((int) $team->id);
    }

    /** Throws AssetRejected (a 422 with this message) when $incoming bytes do not fit. */
    public static function assertRoom(Project $project, int $incoming): void
    {
        self::assertRoomFor($project->team_id !== null ? (int) $project->team_id : null, (int) $project->id, $incoming);
        self::assertDiskSpace($incoming);
    }

    public static function assertRoomFor(?int $teamId, ?int $projectId, int $incoming): void
    {
        $quota = self::quotaBytes();
        if ($quota === 0) {
            return;
        }

        $used = self::usedBytes($teamId, $projectId);
        if ($used + $incoming > $quota) {
            throw new AssetRejected(self::message($used, $quota, $incoming));
        }
    }

    public static function message(int $used, int $quota, int $incoming): string
    {
        return 'Your team has used '.AssetLimits::human($used).' of its '.AssetLimits::human($quota).' of storage, so this '
            .AssetLimits::human($incoming).' file does not fit. Delete pictures or videos the team no longer uses, or ask the administrator for more space.';
    }

    private static function assertDiskSpace(int $incoming): void
    {
        $minimum = max(0, (int) config('press_perf.min_free_disk_mb', 1024)) * 1048576;
        $disk = (string) config('filesystems.disks.'.AssetStore::uploadDisk().'.driver');
        $root = (string) config('filesystems.disks.'.AssetStore::uploadDisk().'.root');
        if ($minimum === 0 || $disk !== 'local' || $root === '') {
            return;
        }

        $free = @disk_free_space(is_dir($root) ? $root : dirname($root));
        if ($free !== false && $free - $incoming < $minimum) {
            throw new AssetRejected('The server is almost out of storage space, so uploads are paused. Ask the administrator to free some space.');
        }
    }
}
