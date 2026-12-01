<?php

namespace App\Services\Press;

use App\Models\Deck;

/**
 * A deck version built before the write lock is taken (EA-5, P-01).
 *
 * Production is one SQLite file: every write transaction is IMMEDIATE and holds the file's only write lock, so while a
 * 300 slide snapshot was being joined, hashed and gzipped inside OpApplier's transaction every other write in the file
 * waited (sessions, the cache, other editors). Reading needs no lock under WAL, so the snapshot is now read and packed
 * first, and the transaction only inserts the prepared row.
 *
 * The snapshot must be the deck the transaction then works on. `fingerprint` is taken from the deck row before any slide
 * is read; inside the lock the freshly locked row must give the same fingerprint, or the prepared copy is thrown away
 * and the caller falls back to building it under the lock (the old behaviour). This holds because every content write
 * that can race an edit goes through OpApplier or VersionService::restore, and both bump the deck's `rev` in the same
 * transaction as the slides they change. A deck-level write that does not bump `rev` (a status or visibility change)
 * still changes `updated_at` and the column itself, both of which are part of the fingerprint. The cache columns that
 * readers write outside any edit (content_hash, hash_rev, preview, preview_rev) are left out, since they say nothing
 * about content.
 */
final class PreparedSnapshot
{
    private const CACHE_COLUMNS = ['content_hash', 'hash_rev', 'preview', 'preview_rev'];

    public function __construct(
        public readonly int $deckId,
        public readonly string $fingerprint,
        public readonly string $json,
        public readonly ?string $packed,
        public readonly string $hash,
        public readonly int $slideCount,
    ) {}

    public static function fingerprint(Deck $deck): string
    {
        $attributes = array_diff_key($deck->getAttributes(), array_flip(self::CACHE_COLUMNS));
        ksort($attributes);

        return hash('sha256', serialize(array_map(fn ($v) => $v === null ? null : (string) $v, $attributes)));
    }

    /** True when $deck (read under the lock) is still the deck this snapshot was built from. */
    public function matches(Deck $deck): bool
    {
        return (int) $deck->id === $this->deckId && ! $deck->isDirty() && self::fingerprint($deck) === $this->fingerprint;
    }
}
