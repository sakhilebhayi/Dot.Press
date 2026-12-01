<?php

namespace App\Services\Press;

use App\Models\Asset;
use App\Models\Deck;
use App\Models\DeckChange;
use App\Models\Project;
use App\Models\Slide;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Applies an operations batch (spec section 8) to the latest stored document in one transaction. On SQLite the
 * connection runs transactions in IMMEDIATE mode (config/database.php), which serialises writers; on other databases the
 * deck row is locked. The same key never applies twice: a repeat returns the stored result.
 */
class OpApplier
{
    public function __construct(
        private readonly DocumentSanitizer $sanitizer,
        private readonly VersionService $versions,
    ) {}

    /**
     * @param  list<mixed>  $ops
     * @return array{seq: int, deck_rev: int, slides: array<int, int>, ids: array<string, int>, skipped: list<array<string, mixed>>}
     */
    public function apply(Deck $deck, ?User $user, string $client, string $key, array $ops): array
    {
        // The deck's `rev` is bumped once per batch and that is what makes the cached hash and library preview stale;
        // the per slide hook (Slide::booted) would only repeat it for every slide written.
        $quiet = Slide::$quiet;
        Slide::$quiet = true;
        try {
            // Everything slow that does not have to see the batch's own writes runs with no lock held (EA-5, P-01): the
            // safety copy is read and packed before the transaction, the auto version and the approval check after it.
            $prepared = $this->destroys($ops) ? $this->versions->prepareSafety((int) $deck->id) : null;
            $committed = null;
            $result = DB::transaction(function () use ($deck, $user, $client, $key, $ops, $prepared, &$committed): array {
                return $this->applyLocked($deck, $user, $client, $key, $ops, $prepared, $committed);
            });
            if ($committed !== null) {
                $this->afterCommit((int) $deck->id, $user, $committed['approved']);
            }

            return $result;
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent request with the same key committed first: answer with what it stored.
            $stored = DeckChange::query()->where('deck_id', $deck->id)->where('key', $key)->first();
            if ($stored === null) {
                throw $e;
            }

            return $this->replay($stored, $user);
        } finally {
            Slide::$quiet = $quiet;
        }
    }

    /**
     * @param  list<mixed>  $ops
     * @return array<string, mixed>
     */
    private function applyLocked(Deck $deck, ?User $user, string $client, string $key, array $ops, ?PreparedSnapshot $prepared, ?array &$committed): array
    {
        $locked = Deck::withoutGlobalScopes()->lockForUpdate()->findOrFail($deck->id);

        $stored = DeckChange::query()->where('deck_id', $locked->id)->where('key', $key)->first();
        if ($stored !== null) {
            return $this->replay($stored, $user);
        }

        $teamId = Project::withoutGlobalScopes()->whereKey($locked->project_id)->value('team_id');
        $batch = new DeckBatch($locked, $this->sanitizer, $this->assetRule($locked, $user, $teamId));

        // What this batch is about to destroy is saved first (see VersionService::safetyBefore). The copy prepared
        // before the lock is used when the deck is still the one it was read from; otherwise it is built here.
        if ($this->destroys($ops)) {
            $removes = $this->has($ops, 'slide.remove');
            $this->versions->safetyBefore($locked, $user, $removes ? 'Before removing slides' : 'Before resizing the deck', $prepared);
        }

        $batch->run($ops);

        if ($batch->applied === []) {
            return [
                'seq' => (int) (DeckChange::query()->where('deck_id', $locked->id)->max('id') ?? 0),
                'deck_rev' => (int) $locked->rev,
                'slides' => [],
                'ids' => [],
                'skipped' => $batch->skipped,
            ];
        }

        $revs = $batch->save();
        $locked->rev = (int) $locked->rev + 1;
        $locked->save();

        $change = DeckChange::create([
            'deck_id' => $locked->id,
            'user_id' => $user?->id,
            'client' => $client,
            'key' => $key,
            'ops' => $batch->applied,
            'created_at' => now(),
        ]);

        $result = [
            'seq' => $change->id,
            'deck_rev' => (int) $locked->rev,
            'slides' => $revs,
            'ids' => $batch->ids(),
            'skipped' => $batch->skipped,
        ];
        $change->update(['result' => $result]);

        foreach ($batch->activity as [$event, $meta]) {
            ActivityRecorder::record($locked, $user, $event, $meta);
        }

        $committed = ['approved' => $locked->status === 'approved'];

        return $result;
    }

    /**
     * After the batch has committed, with no lock held: the auto version (VersionService::autoAfterCommit) and the
     * approval check (Reviews::refreshStatusAfterCommit). Both read and hash the whole deck, which used to happen inside
     * the transaction (317 ms of a 300 slide deck's first batch, during which every other write in the file waited).
     * Each takes the lock again only for its one-row write. The batch itself is stored either way: if one of them
     * cannot get the lock in time, that is reported and the person's edit still answers as saved; the next batch runs
     * both again.
     */
    private function afterCommit(int $deckId, ?User $user, bool $approved): void
    {
        try {
            $this->versions->autoAfterCommit($deckId, $user);
        } catch (QueryException $e) {
            report($e);
        }

        // An approval is bound to the content it approved; the review flow withdraws it when the deck has changed.
        if (! $approved) {
            return;
        }
        try {
            Reviews::refreshStatusAfterCommit($deckId);
        } catch (QueryException $e) {
            report($e);
        }
    }

    /** @param  list<mixed>  $ops */
    private function destroys(array $ops): bool
    {
        return $this->has($ops, 'slide.remove') || $this->has($ops, 'deck.resize');
    }

    /** @param  list<mixed>  $ops */
    private function has(array $ops, string $name): bool
    {
        foreach ($ops as $op) {
            if (is_array($op) && ($op['op'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which asset ids an op may put into the deck. A member of the deck's team may use any asset of that team: the
     * whole library is theirs to see. Anyone else (a person the deck was shared with from outside the team) may only
     * use the assets the deck already uses. Otherwise an outside editor could name any id of the team's library in an
     * op and then read its bytes back through the export, the offline package, a live session or a public link (X-01).
     * People outside the team cannot upload into the team's projects (AssetPolicy::create), so there is no "their own
     * upload" to allow.
     *
     * The deck's ids are read once per batch, and only when an op names an asset, from the stored JSON text with no
     * slide decoded (DeckAccess::assetIdsOfDeck). The batch works in memory, so this is the deck as it was before it.
     *
     * @return Closure(list<int>): bool
     */
    private function assetRule(Deck $locked, ?User $user, mixed $teamId): Closure
    {
        $team = $teamId !== null ? Team::find($teamId) : null;
        $member = $user !== null && $team !== null && DeckAccess::teamRoleKey($user, $team) !== null;
        $used = null;

        return function (array $ids) use ($teamId, $member, $locked, &$used): bool {
            if (! $member) {
                $used ??= array_flip(DeckAccess::assetIdsOfDeck($locked));
                foreach ($ids as $id) {
                    if (! isset($used[$id])) {
                        return false;
                    }
                }
            }

            return Asset::withoutGlobalScopes()
                ->whereIn('id', $ids)
                ->whereIn('project_id', Project::withoutGlobalScopes()->where('team_id', $teamId)->select('id'))
                ->count() === count($ids);
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function replay(DeckChange $stored, ?User $user): array
    {
        if ($stored->user_id !== $user?->id) {
            throw new HttpException(409, 'That key was already used.');
        }

        return $stored->result ?? ['seq' => $stored->id, 'deck_rev' => 0, 'slides' => [], 'ids' => [], 'skipped' => []];
    }
}
