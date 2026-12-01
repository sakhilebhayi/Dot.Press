<?php

namespace App\Services\Press\Privacy;

use App\Models\User;
use App\Services\Press\Assets\AssetStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * EA-2 (D-02). Deleting an account or a team removes its rows by database cascade, but a cascade cannot delete files:
 * the asset files under projects/{id}/ and the export files stayed on disk. This notes, before the rows go, which
 * projects and export files may be affected, and deletes the files once the transaction has committed:
 *
 *   $files = PurgedFiles::forTeams([$team->id]);
 *   $team->purge();
 *   $files->deleteAfterCommit();
 *
 * Only what is really gone is touched: a project directory is removed only when its row no longer exists (a project
 * handed over to a team's owner keeps its files), and an export file only when no export row points at it any more.
 * Files are deleted outside any transaction; a failure is reported and left to press:assets-gc and press:exports-prune,
 * which remain the safety net.
 */
final class PurgedFiles
{
    /**
     * @param  list<int>  $projectIds
     * @param  list<string>  $disks
     * @param  list<array{disk: string, path: string}>  $exports
     */
    private function __construct(private array $projectIds, private array $disks, private array $exports) {}

    /** @param iterable<int> $teamIds */
    public static function forTeams(iterable $teamIds, ?int $userId = null): self
    {
        $teamIds = collect($teamIds)->map(fn ($id) => (int) $id)->all();

        $projects = DB::table('projects')
            ->where(function ($q) use ($teamIds, $userId): void {
                $q->whereIn('team_id', $teamIds === [] ? [0] : $teamIds);
                if ($userId !== null) {
                    $q->orWhere('user_id', $userId);
                }
            })
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $disks = DB::table('assets')->whereIn('project_id', $projects === [] ? [0] : $projects)->distinct()->pluck('disk')
            ->push(AssetStore::uploadDisk())->filter()->unique()->values()->all();

        $exports = DB::table('deck_exports')
            ->whereNotNull('path')
            ->where(function ($q) use ($projects, $userId): void {
                $q->whereIn('deck_id', DB::table('decks')->select('id')->whereIn('project_id', $projects === [] ? [0] : $projects));
                if ($userId !== null) {
                    $q->orWhere('user_id', $userId);
                }
            })
            ->get(['disk', 'path'])
            ->map(fn ($r) => ['disk' => (string) ($r->disk ?: config('press_export.export_disk', 'local')), 'path' => (string) $r->path])
            ->all();

        return new self($projects, $disks, $exports);
    }

    /** The teams the person owns, the projects they created and the exports they made. */
    public static function forUser(User $user): self
    {
        return self::forTeams($user->ownedTeams()->pluck('id'), (int) $user->id);
    }

    /** Deletes the files once the surrounding transaction commits (at once when there is none). */
    public function deleteAfterCommit(): void
    {
        DB::afterCommit(fn () => $this->delete());
    }

    public function delete(): void
    {
        $still = $this->projectIds === [] ? [] : DB::table('projects')->whereIn('id', $this->projectIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach (array_diff($this->projectIds, $still) as $projectId) {
            foreach ($this->disks as $disk) {
                $this->attempt(fn () => Storage::disk($disk)->deleteDirectory("projects/{$projectId}"));
            }
        }

        $paths = array_column($this->exports, 'path');
        $referenced = $paths === [] ? [] : DB::table('deck_exports')->whereIn('path', $paths)->pluck('path')->flip()->all();
        foreach ($this->exports as $export) {
            if (! isset($referenced[$export['path']])) {
                $this->attempt(fn () => Storage::disk($export['disk'])->delete([$export['path'], $export['path'].'.part']));
            }
        }
    }

    private function attempt(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
