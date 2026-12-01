<?php

namespace App\Services\Press;

use App\Models\Deck;
use App\Models\Slide;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copies a deck: slides (with their elements), sections, theme and size. Versions, comments, shares and activity are
 * not copied. Links to other slides of the deck (`#slide:<id>`) are pointed at the copies.
 */
class DeckCloner
{
    /** Rows per bulk INSERT: well under SQLite's bound-variable limit at 14 columns a row. */
    private const INSERT_CHUNK = 100;

    /**
     * EA-8 R2-05: the slides are read, relinked and encoded before the write transaction. The transaction only creates
     * the deck, bulk-inserts the prepared rows and fills in the new ids of the slides that link to other slides, so the
     * SQLite write lock is held for milliseconds instead of for N inserts and N relink saves.
     */
    public function duplicate(Deck $source, User $user, ?string $title = null): Deck
    {
        $slides = Slide::withoutGlobalScopes()->where('deck_id', $source->id)->orderBy('sort_order')->orderBy('id')->get();

        // Links to slides of this deck point at placeholders (`#slide:<token><position>`) until the copies have ids.
        $token = 'dup'.Str::lower(Str::random(20)).'-';
        $placeholders = [];
        foreach ($slides->values() as $position => $slide) {
            $placeholders[(int) $slide->id] = $token.$position;
        }

        $prepared = [];
        foreach ($slides->values() as $position => $slide) {
            // The model's own casts encode the row, so it is stored exactly as a saved Slide would be.
            $row = (new Slide)->forceFill([
                'title' => $slide->title,
                'notes' => $slide->notes,
                'layout' => $slide->layout ?: 'blank',
                'bg' => $slide->bg,
                'transition' => $slide->transition,
                'section_id' => $slide->section_id,
                'hidden' => (bool) $slide->hidden,
                'sort_order' => $position,
                'revision' => 0,
                'els' => $this->relink($slide->els ?? [], $placeholders),
            ])->getAttributes();
            $prepared[] = ['row' => $row, 'linked' => str_contains((string) $row['els'], '#slide:'.$token)];
        }

        return DB::transaction(function () use ($source, $user, $title, $prepared, $token): Deck {
            $copy = Deck::create([
                'project_id' => $source->project_id,
                'user_id' => $user->id,
                'title' => Str::limit($title ?? 'Copy of '.$source->title, 255, ''),
                'theme' => $source->theme,
                'sort_order' => (int) $source->sort_order,
                'w' => $source->w,
                'h' => $source->h,
                'sections' => $source->sections ?? [],
                // A private deck gives a private copy (EA-1 S-03): duplicating must never widen who can read it.
                'visibility' => $source->visibility === 'private' ? 'private' : 'team',
            ]);

            $this->insertSlides($copy, $prepared, $token);

            ActivityRecorder::record($copy, $user, 'created', ['from' => $source->id]);

            return $copy;
        });
    }

    /**
     * Bulk-insert the prepared rows, then point the placeholder links at the new ids. SQLite gives one deck's rows
     * ascending ids in insertion order, and the deck is brand new, so its slides in id order are the rows in order.
     *
     * @param  list<array{row: array<string, mixed>, linked: bool}>  $prepared
     */
    private function insertSlides(Deck $copy, array $prepared, string $token): void
    {
        if ($prepared === []) {
            return;
        }
        $now = $copy->freshTimestampString();
        $rows = array_map(fn (array $slide): array => $slide['row'] + ['deck_id' => $copy->id, 'created_at' => $now, 'updated_at' => $now], $prepared);
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table('slides')->insert($chunk);
        }

        if (! in_array(true, array_column($prepared, 'linked'), true)) {
            return;
        }
        $ids = DB::table('slides')->where('deck_id', $copy->id)->orderBy('id')->pluck('id')->all();
        $pattern = '/#slide:'.preg_quote($token, '/').'(\d+)/';
        foreach ($prepared as $position => $slide) {
            if (! $slide['linked']) {
                continue;
            }
            $els = (string) preg_replace_callback($pattern, fn (array $m): string => '#slide:'.$ids[(int) $m[1]], (string) $slide['row']['els']);
            DB::table('slides')->where('id', $ids[$position])->update(['els' => $els]);
        }
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @param  array<int, int|string>  $map
     * @return array<int|string, mixed>
     */
    private function relink(array $node, array $map): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->relink($value, $map);
            } elseif (is_string($value) && ($key === 'link' || $key === 'href') && preg_match('/^#slide:(\d+)$/', $value, $m) && isset($map[(int) $m[1]])) {
                $node[$key] = '#slide:'.$map[(int) $m[1]];
            }
        }

        return $node;
    }
}
