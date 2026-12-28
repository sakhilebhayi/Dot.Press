<?php

namespace Tests\Feature\Press\Performance;

use App\Models\Deck;
use App\Models\DeckVersion;
use App\Models\Slide;
use App\Services\Press\DeckHash;
use App\Services\Press\OpApplier;
use App\Services\Press\VersionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Press\MakesDecks;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5, P-01: the whole-deck work (snapshot, content hash) runs with no write lock held. On SQLite every transaction is
 * IMMEDIATE, so whatever runs inside OpApplier's transaction makes every other writer of the file wait.
 *
 * "Inside the lock" is measured as: a query that ran while the transaction level was above the level the test itself
 * started at (RefreshDatabase wraps each test in one transaction).
 */
class SnapshotOutsideLockTest extends TestCase
{
    use KnowsTheDatabase;
    use MakesDecks;
    use RefreshDatabase;

    /** @var list<string> */
    private array $inLock = [];

    private int $base = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function watch(): void
    {
        $this->base = DB::transactionLevel();
        $this->inLock = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q): void {
            if ($q->connection->transactionLevel() > $this->base) {
                $this->inLock[] = self::plainSql($q->sql);
            }
        });
    }

    /** Queries that read every slide of a deck: the snapshot (DeckDocument::chunks) and the hash (DeckHash::compute). */
    private function wholeDeckReadsInLock(): array
    {
        return array_values(array_filter($this->inLock, fn (string $sql) => preg_match('/select .*"els".* from "slides" where "deck_id" = \?/i', $sql) === 1));
    }

    private function deckWith(int $slides): array
    {
        $user = $this->owner();
        $deck = $this->deckFor($user, 'Big', $slides);
        foreach ($deck->slides as $i => $slide) {
            $slide->els = [$this->shape('s'.$i.'a'), $this->shape('s'.$i.'b')];
            $slide->save();
        }

        return [$user, $deck->fresh()];
    }

    public function test_the_first_batch_stores_its_auto_version_without_reading_the_whole_deck_under_the_lock(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$user, $deck] = $this->deckWith(12);
        $first = $deck->slides()->orderBy('sort_order')->first();

        $this->watch();
        $this->ops($user, $deck, [['op' => 'el.set', 'slide' => $first->id, 'id' => 's0a', 'p' => ['x' => 333]]])->assertOk();

        $this->assertSame([], $this->wholeDeckReadsInLock(), 'the snapshot or hash was read inside the transaction');
        $version = DeckVersion::where('deck_id', $deck->id)->sole();
        $this->assertSame('auto', $version->kind);
        // The auto version is the deck after the batch, exactly as stored.
        $doc = json_decode($version->snapshot, true);
        $this->assertSame(333, $doc['slides'][0]['els'][0]['x']);
        $this->assertSame(12, $version->slide_count);
        $this->assertSame(DeckHash::compute($deck->fresh()), $version->hash);
    }

    public function test_a_slide_remove_saves_the_deck_before_it_without_reading_the_whole_deck_under_the_lock(): void
    {
        [$user, $deck] = $this->deckWith(12);
        $last = $deck->slides()->orderByDesc('sort_order')->first();

        $this->watch();
        $this->ops($user, $deck, [['op' => 'slide.remove', 'id' => $last->id]])->assertOk();

        $this->assertSame([], $this->wholeDeckReadsInLock());
        $safety = DeckVersion::where('deck_id', $deck->id)->where('label', 'Before removing slides')->sole();
        $doc = json_decode($safety->snapshot, true);
        $this->assertCount(12, $doc['slides']);
        $this->assertContains($last->id, array_column($doc['slides'], 'id'));
        $this->assertSame(11, Slide::where('deck_id', $deck->id)->count());
    }

    public function test_a_restore_takes_its_safety_copy_without_reading_the_whole_deck_under_the_lock(): void
    {
        [$user, $deck] = $this->deckWith(6);
        $versions = app(VersionService::class);
        $v = $versions->create($deck, $user, 'manual', 'keep');
        Slide::where('deck_id', $deck->id)->orderByDesc('sort_order')->first()->delete();

        $this->watch();
        $versions->restore($deck->fresh(), $v, $user);

        $this->assertSame([], $this->wholeDeckReadsInLock());
        $safety = DeckVersion::where('deck_id', $deck->id)->where('kind', 'restore')->sole();
        $this->assertCount(5, json_decode($safety->snapshot, true)['slides']);
        $this->assertSame(6, Slide::where('deck_id', $deck->id)->count());
    }

    public function test_a_safety_copy_prepared_before_another_batch_committed_is_rebuilt_under_the_lock(): void
    {
        [$user, $deck] = $this->deckWith(4);
        $versions = app(VersionService::class);
        $first = $deck->slides()->orderBy('sort_order')->first();

        // Prepared, then another editor's batch commits before this request gets the lock.
        $prepared = $versions->prepareSafety((int) $deck->id);
        $this->assertNotNull($prepared);
        app(OpApplier::class)->apply($deck, $user, 'other', 'k-'.Str::uuid(), [['op' => 'el.set', 'slide' => $first->id, 'id' => 's0a', 'p' => ['x' => 777]]]);
        DeckVersion::query()->delete(); // the other batch's auto version would otherwise make the copy unnecessary

        $version = DB::transaction(function () use ($versions, $deck, $user, $prepared) {
            $locked = Deck::withoutGlobalScopes()->lockForUpdate()->findOrFail($deck->id);
            $this->assertFalse($prepared->matches($locked));

            return $versions->safetyBefore($locked, $user, 'Before removing slides', $prepared);
        });

        // The copy is the deck the batch would destroy: it has the other editor's change, not the stale read.
        $this->assertSame(777, json_decode($version->snapshot, true)['slides'][0]['els'][0]['x']);
    }

    public function test_a_prepared_copy_is_used_only_while_the_deck_row_is_unchanged(): void
    {
        [$user, $deck] = $this->deckWith(2);
        $prepared = app(VersionService::class)->prepare((int) $deck->id);

        $this->assertTrue($prepared->matches(Deck::withoutGlobalScopes()->find($deck->id)));

        // Readers filling in the cached hash or preview do not make it stale...
        DB::table('decks')->where('id', $deck->id)->update(['content_hash' => 'x', 'hash_rev' => 99]);
        $this->assertTrue($prepared->matches(Deck::withoutGlobalScopes()->find($deck->id)));

        // ...any real change of the row does: a new rev, or a status change that does not bump it.
        DB::table('decks')->where('id', $deck->id)->update(['status' => 'in_review']);
        $this->assertFalse($prepared->matches(Deck::withoutGlobalScopes()->find($deck->id)));
        DB::table('decks')->where('id', $deck->id)->update(['status' => 'draft', 'rev' => 5]);
        $this->assertFalse($prepared->matches(Deck::withoutGlobalScopes()->find($deck->id)));
    }

    public function test_the_auto_version_after_commit_is_taken_once_even_when_two_requests_race(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$user, $deck] = $this->deckWith(3);
        $versions = app(VersionService::class);

        $this->assertNotNull($versions->autoAfterCommit((int) $deck->id, $user));
        // The second request finds the version the first just stored.
        $this->assertNull($versions->autoAfterCommit((int) $deck->id, $user));
        $this->assertSame(1, DeckVersion::where('deck_id', $deck->id)->count());
    }

    public function test_an_approved_deck_drops_to_draft_after_a_change_with_the_hash_taken_outside_the_lock(): void
    {
        [$user, $deck] = $this->deckWith(5);
        $deck->forceFill(['status' => 'approved', 'approved_hash' => DeckHash::compute($deck), 'approved_at' => now()])->save();
        $first = $deck->slides()->orderBy('sort_order')->first();

        $this->watch();
        $this->ops($user, $deck, [['op' => 'el.set', 'slide' => $first->id, 'id' => 's0a', 'p' => ['x' => 5]]])->assertOk();

        $this->assertSame([], $this->wholeDeckReadsInLock());
        $this->assertSame('draft', $deck->fresh()->status);
    }
}
