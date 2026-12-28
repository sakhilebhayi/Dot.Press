<?php

namespace App\Services\Press\Housekeeping;

use App\Console\Commands\PruneDeckChanges;
use App\Models\DeckChange;
use App\Models\DeckPresence;
use Illuminate\Support\Facades\DB;

/**
 * Operations-log retention, shared by `press:prune-changes` (the scheduler) and InlineHousekeeping. Rows older than
 * the window are deleted except the newest of them per deck, which becomes a `tombstone`: its only op is deck.reload
 * and it marks how far back the log still reaches, so a client whose last seen seq is older than a tombstone is
 * answered `stale` and reloads the document. Also clears presence rows that nobody refreshed.
 *
 * The tombstone is written first and the older rows are then deleted in slices, each slice its own short statement:
 * a client older than the tombstone is already sent to reload, so it never reads a half-pruned log, and no slice
 * holds the SQLite write lock (and so every editor's save) for long.
 */
final class ChangeLogPruner
{
    private const SLICE = 2000;

    public function prune(int $days = 14): int
    {
        $cutoff = now()->subDays(max(1, $days));
        $deleted = 0;

        // EA-8 R2-10: answered from deck_changes(created_at, deck_id) alone. The unary + keeps SQLite's planner from
        // choosing the (deck_id, id) index to avoid a sort, which reads the whole log instead of the old rows.
        $deckIds = DeckChange::query()->where('created_at', '<', $cutoff)->selectRaw('+deck_id as deck_id')->distinct()->pluck('deck_id');

        foreach ($deckIds as $deckId) {
            $newestOld = DeckChange::query()->where('deck_id', $deckId)->where('created_at', '<', $cutoff)->max('id');
            if ($newestOld === null) {
                continue;
            }

            // The last clean-up's tombstone goes in the same step: a deck may have only one (unique deck_id and key).
            $deleted += DB::transaction(function () use ($deckId, $newestOld): int {
                $replaced = DeckChange::query()->where('deck_id', $deckId)->where('key', PruneDeckChanges::TOMBSTONE_KEY)->where('id', '<', $newestOld)->delete();
                DeckChange::query()->whereKey($newestOld)->update([
                    'key' => PruneDeckChanges::TOMBSTONE_KEY,
                    'client' => 'server',
                    'ops' => json_encode([['op' => 'deck.reload']]),
                    'result' => null,
                ]);

                return $replaced;
            });

            do {
                $ids = DeckChange::query()->where('deck_id', $deckId)->where('id', '<', $newestOld)->orderBy('id')->limit(self::SLICE)->pluck('id');
                $slice = $ids->isEmpty() ? 0 : DeckChange::query()->whereIn('id', $ids)->delete();
                $deleted += $slice;
            } while ($ids->count() === self::SLICE);
        }

        DeckPresence::query()->where('seen_at', '<', now()->subMinutes(2))->delete();

        return $deleted;
    }
}
