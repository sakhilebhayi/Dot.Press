<?php

namespace App\Services\Press;

use App\Models\Deck;
use App\Models\DeckChange;
use App\Models\DeckVersion;
use App\Models\Slide;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Version history: a snapshot is the DeckDocument::toArray output as JSON. Kinds: `auto` (taken after an accepted
 * batch when no version is newer than 20 minutes), `manual` (named by a person), `restore` (the safety copy taken just
 * before a restore, so a restore can itself be undone) and `approved` (written by the review flow). Manual, approved
 * and restore versions are kept; only the 40 newest `auto` versions are.
 */
class VersionService
{
    public const KINDS = ['auto', 'manual', 'restore', 'approved'];

    public const AUTO_INTERVAL_MINUTES = 20;

    public const KEEP_AUTO = 40;

    /**
     * Entry point for other services (the review flow stores `approved` versions through it).
     */
    public static function snapshot(Deck $deck, ?User $actor, string $kind, ?string $label = null): DeckVersion
    {
        return app(self::class)->create($deck, $actor, $kind, $label);
    }

    /**
     * Stores a version of the deck. A $prepared snapshot (see PreparedSnapshot) is used when it is still this deck;
     * otherwise the snapshot is built here, which is the slow part (a 300 slide deck: about 200 ms and 59 MB).
     */
    public function create(Deck $deck, ?User $user, string $kind, ?string $label = null, ?PreparedSnapshot $prepared = null): DeckVersion
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new RuntimeException("Unknown version kind {$kind}");
        }

        $prepared = $prepared !== null && $prepared->matches($deck) ? $prepared : $this->build($deck);

        $version = new DeckVersion;
        $version->forceFill([
            'deck_id' => $deck->id,
            'user_id' => $user?->id,
            'kind' => $kind,
            'label' => $label === null ? null : Str::limit(trim($label), 120, ''),
            'hash' => $prepared->hash,
            'slide_count' => $prepared->slideCount,
            'size' => strlen($prepared->json),
            'created_at' => now(),
        ]);
        // Already packed outside the lock: set the stored form directly instead of through the model's mutator.
        $version->setRawAttributes(['snapshot' => $prepared->packed] + $version->getAttributes());
        $version->save();

        $this->prune($deck);

        return $version;
    }

    /**
     * Reads and packs a snapshot of the deck as it is stored now. Needs no transaction: call it before taking the write
     * lock and hand the result to create(), safetyBefore() or the restore. Returns null when the newest version already
     * holds exactly this content ($unlessHash).
     */
    public function prepare(int $deckId, ?string $unlessHash = null): ?PreparedSnapshot
    {
        $deck = Deck::withoutGlobalScopes()->find($deckId);
        if ($deck === null) {
            return null;
        }

        return $this->build($deck, $unlessHash);
    }

    /** @return ($unlessHash is null ? PreparedSnapshot : PreparedSnapshot|null) */
    private function build(Deck $deck, ?string $unlessHash = null): ?PreparedSnapshot
    {
        // The fingerprint is taken from the row before any slide is read (see PreparedSnapshot).
        $fingerprint = PreparedSnapshot::fingerprint($deck);
        $hash = DeckHash::current($deck);
        if ($unlessHash !== null && $unlessHash === $hash) {
            return null;
        }

        // The snapshot is the stored JSON of every slide, joined, never decoded (see DeckDocument::chunks), then packed.
        // Taking one used to need 190 MB of PHP memory for a 300 slide deck.
        $json = DeckDocument::json($deck);

        return new PreparedSnapshot(
            deckId: (int) $deck->id,
            fingerprint: $fingerprint,
            json: $json,
            packed: DeckVersion::pack($json),
            hash: $hash,
            slideCount: DB::table('slides')->where('deck_id', $deck->id)->count(),
        );
    }

    /**
     * The auto-version rule, run after every accepted batch: no version newer than 20 minutes and a deck that differs
     * from the last stored one. This form builds the snapshot where it is called; OpApplier uses autoAfterCommit().
     */
    public function autoIfDue(Deck $deck, ?User $user): ?DeckVersion
    {
        $last = $this->lastIfNotRecent($deck->id, self::AUTO_INTERVAL_MINUTES);
        if ($last === false) {
            return null;
        }
        if ($last !== null && $last->hash === DeckHash::current($deck)) {
            return null;
        }

        return $this->create($deck, $user, 'auto');
    }

    /**
     * The auto-version rule for a batch that has just committed, run outside its transaction (EA-5, P-01). The snapshot
     * is read and packed with no lock held; a short transaction then checks that the deck is still the one that was
     * read and that no other request took the version meanwhile, and inserts the row.
     *
     * When the deck moved on between the read and the lock (another batch committed), the snapshot is read again, once.
     * If it moved again, nothing is stored: every batch runs this rule after it commits, so the batch that moved the
     * deck takes the version itself. An auto version is a periodic checkpoint of whatever the deck is, so the newer
     * state is just as good a checkpoint as ours.
     */
    public function autoAfterCommit(int $deckId, ?User $user): ?DeckVersion
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $last = $this->lastIfNotRecent($deckId, self::AUTO_INTERVAL_MINUTES);
            if ($last === false) {
                return null;
            }
            $prepared = $this->prepare($deckId, $last?->hash);
            if ($prepared === null) {
                return null;
            }

            $stored = DB::transaction(function () use ($deckId, $user, $prepared): DeckVersion|false|null {
                $locked = Deck::withoutGlobalScopes()->lockForUpdate()->find($deckId);
                if ($locked === null) {
                    return null;
                }
                if (! $prepared->matches($locked)) {
                    return false;
                }
                // Another request may have stored a version while this one was reading.
                if ($this->lastIfNotRecent($deckId, self::AUTO_INTERVAL_MINUTES) === false) {
                    return null;
                }

                return $this->create($locked, $user, 'auto', null, $prepared);
            });

            if ($stored !== false) {
                return $stored;
            }
        }

        return null;
    }

    /**
     * The newest version (id, hash) when none is newer than $minutes; false when one is; null when there is none.
     */
    private function lastIfNotRecent(int $deckId, int $minutes): DeckVersion|false|null
    {
        $last = DeckVersion::query()->where('deck_id', $deckId)->orderByDesc('id')->first(['id', 'hash', 'created_at']);

        if ($last !== null && $last->created_at->gt(now()->subMinutes($minutes))) {
            return false;
        }

        return $last;
    }

    /**
     * Called before a batch that destroys content (it removes slides or resizes the deck). The history is otherwise
     * written after a batch, so what such a batch removed would exist nowhere unless an older snapshot happened to be
     * close. One copy per two minutes at most: a person deleting slides one after another gets one safety copy of the
     * deck as it stood before the first of them, not one per click.
     *
     * Runs inside the batch's transaction, because the copy must be the deck exactly as the batch finds it. OpApplier
     * prepares the copy before it takes the lock (prepareSafety()); it is used when the deck has not changed since, and
     * otherwise the copy is built here as before.
     */
    public function safetyBefore(Deck $deck, ?User $user, string $why, ?PreparedSnapshot $prepared = null): ?DeckVersion
    {
        $recent = DeckVersion::query()->where('deck_id', $deck->id)->where('created_at', '>', now()->subMinutes(2))->exists();
        if ($recent) {
            return null;
        }
        $prepared = $prepared !== null && $prepared->matches($deck) ? $prepared : null;
        $last = DeckVersion::query()->where('deck_id', $deck->id)->orderByDesc('id')->first(['id', 'hash']);
        $hash = $prepared !== null ? $prepared->hash : DeckHash::current($deck);
        if ($last !== null && $last->hash === $hash) {
            return null; // the newest version already is this deck
        }

        return $this->create($deck, $user, 'auto', Str::limit($why, 120, ''), $prepared);
    }

    /**
     * The safety copy safetyBefore() would take, built with no lock held. Null when none will be needed (a version is
     * younger than two minutes, or the newest one already holds this content); safetyBefore() checks both again.
     */
    public function prepareSafety(int $deckId): ?PreparedSnapshot
    {
        $last = $this->lastIfNotRecent($deckId, 2);
        if ($last === false) {
            return null;
        }

        return $this->prepare($deckId, $last?->hash);
    }

    /**
     * Newest first, without the snapshot body.
     *
     * @return array{versions: list<array<string, mixed>>, next_before: int|null}
     */
    public function list(Deck $deck, int $limit = 50, ?int $before = null): array
    {
        $limit = max(1, min(200, $limit));

        $rows = DeckVersion::query()
            ->where('deck_id', $deck->id)
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->with('user:id,name')
            ->get(['id', 'deck_id', 'user_id', 'kind', 'label', 'hash', 'slide_count', 'size', 'created_at']);

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return [
            'versions' => $rows->map(fn (DeckVersion $v) => $this->present($v))->values()->all(),
            'next_before' => $more ? $rows->last()->id : null,
        ];
    }

    public function find(Deck $deck, int $id): DeckVersion
    {
        return DeckVersion::query()->where('deck_id', $deck->id)->with('user:id,name')->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(DeckVersion $version, bool $withSnapshot = false): array
    {
        $out = [
            'id' => $version->id,
            'kind' => $version->kind,
            'label' => $version->label,
            'author' => $version->user ? ['id' => $version->user->id, 'name' => $version->user->name] : null,
            'slide_count' => $version->slide_count,
            'size' => $version->size,
            'hash' => $version->hash,
            'created_at' => $version->created_at?->toIso8601String(),
        ];

        if ($withSnapshot) {
            $out['snapshot'] = json_decode($version->snapshot, true);
        }

        return $out;
    }

    /**
     * Rewrites the deck to a stored snapshot. A `restore` safety copy of the current state is stored first. Slides that
     * the snapshot has keep or get back their original ids; slides it does not have are deleted. The change log gets one
     * row whose only op is deck.reload.
     *
     * @return array{seq: int, deck_rev: int, safety_version: int}
     */
    public function restore(Deck $deck, DeckVersion $version, ?User $user): array
    {
        $document = json_decode($version->snapshot, true);
        if (! is_array($document) || ! is_array($document['deck'] ?? null) || ! is_array($document['slides'] ?? null) || $document['slides'] === []) {
            throw new RuntimeException('This version cannot be restored.');
        }

        // The safety copy is read and packed before the lock (EA-5, P-01); create() rebuilds it under the lock if the
        // deck changed in between.
        $prepared = $this->prepare((int) $deck->id);

        return DB::transaction(function () use ($deck, $version, $user, $document, $prepared): array {
            $locked = Deck::withoutGlobalScopes()->lockForUpdate()->findOrFail($deck->id);
            $safety = $this->create($locked, $user, 'restore', 'Before restoring '.($version->label ?: 'version '.$version->id), $prepared);

            $existing = Slide::withoutGlobalScopes()->where('deck_id', $locked->id)->get()->keyBy('id');
            $wanted = [];
            foreach ($document['slides'] as $position => $data) {
                $wanted[(int) $data['id']] = true;
            }

            $gone = $existing->keys()->reject(fn ($id) => isset($wanted[$id]))->all();
            if ($gone !== []) {
                Slide::withoutGlobalScopes()->whereIn('id', $gone)->delete();
            }

            $seen = [];
            foreach ($document['slides'] as $position => $data) {
                $id = (int) $data['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;

                $attributes = [
                    'title' => $data['title'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'layout' => $data['layout'] ?? 'blank',
                    'bg' => $data['bg'] ?? null,
                    'transition' => $data['transition'] ?? null,
                    'section_id' => $data['section_id'] ?? null,
                    'hidden' => (bool) ($data['hidden'] ?? false),
                    'els' => $data['els'] ?? [],
                    'sort_order' => $position,
                ];

                $slide = $existing->get($id);
                if ($slide === null) {
                    // A deleted slide comes back under its own id, unless that id has since been taken elsewhere.
                    $slide = new Slide;
                    $slide->deck_id = $locked->id;
                    if (! Slide::withoutGlobalScopes()->whereKey($id)->exists()) {
                        $slide->id = $id;
                    }
                    $slide->revision = (int) ($data['rev'] ?? 0);
                }

                $slide->forceFill($attributes);
                $slide->revision = (int) $slide->revision + 1;
                $slide->save();
            }

            $theme = $document['deck']['theme'] ?? null;
            $locked->title = (string) ($document['deck']['title'] ?? $locked->title);
            $locked->w = (int) ($document['deck']['w'] ?? $locked->w);
            $locked->h = (int) ($document['deck']['h'] ?? $locked->h);
            $locked->theme = is_array($theme) ? $theme : null;
            $locked->sections = is_array($document['deck']['sections'] ?? null) ? array_values($document['deck']['sections']) : [];
            $locked->rev = (int) $locked->rev + 1;
            $locked->save();

            $this->settleStatusAfterRestore($locked, $version);

            $change = DeckChange::create([
                'deck_id' => $locked->id,
                'user_id' => $user?->id,
                'client' => 'server',
                'key' => 'restore-'.Str::uuid(),
                'ops' => [['op' => 'deck.reload']],
                'created_at' => now(),
            ]);

            ActivityRecorder::record($locked, $user, 'version.restored', ['version' => $version->id, 'label' => $version->label]);

            return ['seq' => $change->id, 'deck_rev' => $locked->rev, 'safety_version' => $safety->id];
        });
    }

    /**
     * An approval belongs to exact content (DeckHash). After a restore the deck is approved again when, and only when,
     * the version restored is an approved one and the deck now hashes to exactly what was approved. Any other restore
     * leaves an approved deck to drop back to draft like every other change.
     */
    private function settleStatusAfterRestore(Deck $deck, DeckVersion $version): void
    {
        Reviews::refreshStatus($deck);

        if ($version->kind !== 'approved' || $version->hash !== DeckHash::compute($deck)) {
            return;
        }

        $deck->forceFill(['status' => 'approved', 'approved_hash' => $version->hash, 'approved_at' => $version->created_at])->save();
    }

    private function prune(Deck $deck): void
    {
        $cutoff = DeckVersion::query()
            ->where('deck_id', $deck->id)
            ->where('kind', 'auto')
            ->orderByDesc('id')
            ->skip(self::KEEP_AUTO)
            ->take(1)
            ->value('id');

        if ($cutoff !== null) {
            DeckVersion::query()->where('deck_id', $deck->id)->where('kind', 'auto')->where('id', '<=', $cutoff)->delete();
        }
    }
}
