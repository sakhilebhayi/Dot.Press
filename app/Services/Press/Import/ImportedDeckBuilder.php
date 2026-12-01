<?php

namespace App\Services\Press\Import;

use App\Models\Deck;
use App\Models\Project;
use App\Models\Slide;
use App\Models\User;
use App\Services\Press\ActivityRecorder;
use App\Services\Press\DocumentSanitizer;
use App\Services\Press\InvalidDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Turns an ImportResult into a Deck and its Slides, owned by the importing user, in their current team's workspace project.
 * Pictures go through the asset pipeline (App\Services\Press\Assets\AssetStore) when it exists; without it they are
 * skipped and the report says so.
 */
final class ImportedDeckBuilder
{
    private const ASSET_STORE = 'App\\Services\\Press\\Assets\\AssetStore';

    /** Rows per bulk INSERT: well under SQLite's bound-variable limit at 14 columns a row. */
    private const INSERT_CHUNK = 100;

    /**
     * @return array{deck: Deck, report: list<array{slide: ?int, element: ?string, kind: string, message: string}>}
     */
    public static function build(User $user, ImportResult $result, ?string $fileName = null): array
    {
        $team = $user->currentTeam;
        if ($team === null) {
            throw new RuntimeException('Choose a team before importing a presentation.');
        }
        $project = Project::firstOrCreate(
            ['team_id' => $team->id, 'name' => 'Dot.Press Workspace'],
            ['user_id' => $user->id, 'slug' => 'dot-press-workspace', 'settings' => ['theme' => 'default']],
        );
        Gate::forUser($user)->authorize('create', [Deck::class, $project]);

        self::storeMedia($user, $project, $result);

        // EA-8 R2-05: everything slow (sanitising every element, remapping links, JSON encoding) is done here, before
        // the write transaction. The transaction then only creates the deck, inserts the prepared rows in bulk and fills
        // in the new slide ids of the few slides that link to other slides, so the SQLite write lock (which every
        // editor's save waits on) is held for milliseconds, not for the whole build.
        $report = [];
        $prepared = self::prepare($result, $fileName, $report);

        $deck = DB::transaction(function () use ($user, $project, $prepared): Deck {
            $deck = Deck::create($prepared['deck'] + [
                'project_id' => $project->id,
                'user_id' => $user->id,
                'sort_order' => (int) ($project->decks()->max('sort_order') ?? -1) + 1,
            ]);
            self::insertSlides($deck, $prepared['slides'], $prepared['token']);

            return $deck;
        });

        ActivityRecorder::record($deck, $user, 'imported', ['slides' => count($result->slides), 'from' => 'pptx']);

        return ['deck' => $deck, 'report' => array_merge($result->report, $report)];
    }

    /**
     * The deck's fields and every slide row, ready to insert, built outside the write lock. A link to another slide of
     * the deck points at a placeholder (`#slide:<token><position>`) that passes the document rules; insertSlides()
     * swaps in the real id once the rows exist.
     *
     * @param  list<array{slide: ?int, element: ?string, kind: string, message: string}>  $report
     * @return array{deck: array<string, mixed>, slides: list<array{row: array<string, mixed>, linked: bool}>, token: string}
     */
    private static function prepare(ImportResult $result, ?string $fileName, array &$report): array
    {
        $d = $result->deck;
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || $title === 'Imported presentation') {
            $title = $fileName !== null && $fileName !== '' ? self::titleFromFile($fileName) : 'Imported presentation';
        }
        // Deck- and slide-level fields go through the same document rules as every other write path (EA-1 X-10):
        // the renderers re-validate them too, but the stored document must never hold raw PPTX strings.
        $san = new DocumentSanitizer;
        $theme = null;
        if (isset($d['theme'])) {
            try {
                $theme = $san->theme($d['theme']);
            } catch (InvalidDocument) {
                $theme = DocumentSanitizer::defaultTheme();
                $report[] = ['slide' => null, 'element' => null, 'kind' => 'unsupported', 'message' => 'The theme could not be read safely, so the default theme is used.'];
            }
        }
        $sections = [];
        foreach (is_array($d['sections'] ?? null) ? $d['sections'] : [] as $section) {
            try {
                $sections[] = $san->section($section);
            } catch (InvalidDocument) {
                // An unusable name (empty, control characters) keeps the section under a plain one; a section whose
                // id breaks the rules is left out and its slides stay, unsectioned.
                try {
                    $sections[] = $san->section(['id' => $section['id'] ?? null, 'title' => 'Section '.(count($sections) + 1)]);
                } catch (InvalidDocument) {
                }
            }
        }
        $sectionIds = array_column($sections, 'id');

        // Placeholders for the new slide ids: letters, digits and a dash, as the document rules allow in `#slide:`.
        $token = 'imp'.Str::lower(Str::random(20)).'-';
        $placeholders = [];
        foreach ($result->slides as $n => $s) {
            $placeholders[(string) $s['id']] = $token.$n;
        }

        $slides = [];
        foreach ($result->slides as $n => $s) {
            $fields = $san->slideFieldsLenient(array_filter([
                'notes' => ($s['notes'] ?? '') !== '' ? $s['notes'] : null,
                'bg' => $s['bg'] ?? null,
                'transition' => $s['transition'] ?? null,
                'section_id' => $s['section_id'] ?? null,
            ], fn ($value) => $value !== null));
            $sectionId = $fields['section_id'] ?? null;

            $els = self::sanitize(self::remapLinks($s['els'], $placeholders), $n + 1, $report);
            if (strlen((string) json_encode($els)) > 2 * 1048576) {
                $els = array_slice($els, 0, 150);
            }

            // The model's own casts encode the row, so it is stored exactly as Slide::create would store it.
            $row = (new Slide)->forceFill([
                'title' => mb_substr((string) ($s['title'] ?? 'Slide '.($n + 1)), 0, 255),
                'notes' => ($fields['notes'] ?? '') !== '' ? $fields['notes'] : null,
                'layout' => 'blank',
                'sort_order' => $n,
                'els' => $els,
                'bg' => $fields['bg'] ?? null,
                'transition' => $fields['transition'] ?? null,
                'section_id' => in_array($sectionId, $sectionIds, true) ? $sectionId : null,
                'hidden' => (bool) ($s['hidden'] ?? false),
            ])->getAttributes();

            $slides[] = ['row' => $row, 'linked' => str_contains((string) $row['els'], '#slide:'.$token)];
        }

        return [
            'deck' => [
                'title' => mb_substr($title, 0, 255),
                'theme' => $theme,
                'w' => (int) ($d['w'] ?? 1920),
                'h' => (int) ($d['h'] ?? 1080),
                'status' => 'draft',
                'visibility' => 'private',
                'rev' => 0,
                'sections' => $sections,
            ],
            'slides' => $slides,
            'token' => $token,
        ];
    }

    /**
     * Inside the write transaction: bulk-insert the prepared rows, then point the placeholder links at the new ids.
     * SQLite gives the rows of one deck ascending ids in insertion order, and the deck is brand new, so its slides in
     * id order are the prepared rows in order.
     *
     * @param  list<array{row: array<string, mixed>, linked: bool}>  $slides
     */
    private static function insertSlides(Deck $deck, array $slides, string $token): void
    {
        if ($slides === []) {
            return;
        }
        $now = $deck->freshTimestampString();
        $rows = array_map(fn (array $slide): array => $slide['row'] + ['deck_id' => $deck->id, 'created_at' => $now, 'updated_at' => $now], $slides);
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table('slides')->insert($chunk);
        }

        if (! in_array(true, array_column($slides, 'linked'), true)) {
            return;
        }
        $ids = DB::table('slides')->where('deck_id', $deck->id)->orderBy('id')->pluck('id')->all();
        $pattern = '/#slide:'.preg_quote($token, '/').'(\d+)/';
        foreach ($slides as $n => $slide) {
            if (! $slide['linked']) {
                continue;
            }
            $els = (string) preg_replace_callback($pattern, fn (array $m): string => '#slide:'.$ids[(int) $m[1]], (string) $slide['row']['els']);
            DB::table('slides')->where('id', $ids[$n])->update(['els' => $els]);
        }
    }

    /**
     * The document rules (App\Services\Press\DocumentSanitizer, when it is there) have the last word: an element they
     * refuse is left out and reported, one they accept is stored in their cleaned form.
     *
     * @param  list<array<string, mixed>>  $els
     * @param  list<array{slide: ?int, element: ?string, kind: string, message: string}>  $report
     * @return list<array<string, mixed>>
     */
    private static function sanitize(array $els, int $slideNo, array &$report): array
    {
        $class = 'App\\Services\\Press\\DocumentSanitizer';
        if (! class_exists($class)) {
            return $els;
        }
        $san = new $class;
        $out = [];
        foreach ($els as $el) {
            try {
                $out[] = $san->element($el);
            } catch (Throwable $e) {
                $report[] = ['slide' => $slideNo, 'element' => $el['id'] ?? null, 'kind' => 'unsupported', 'message' => 'An element was left out because it breaks the document rules ('.mb_substr($e->getMessage(), 0, 80).').'];
            }
        }

        return $out;
    }

    private static function titleFromFile(string $name): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[\x00-\x1F]+/', ' ', $base));

        return $base !== '' ? $base : 'Imported presentation';
    }

    private static function storeMedia(User $user, Project $project, ImportResult $result): void
    {
        if ($result->media === []) {
            return;
        }
        if (! class_exists(self::ASSET_STORE)) {
            // No asset pipeline: drop the picture elements and say so.
            foreach ($result->slides as $si => &$slide) {
                $slide['els'] = array_values(array_filter($slide['els'], fn ($el) => ! (in_array($el['type'] ?? null, ['image'], true) && isset($el['src']['import']))));
                if (is_array($slide['bg'] ?? null) && isset($slide['bg']['img'])) {
                    $slide['bg'] = null;
                }
            }
            unset($slide);
            $result->report[] = ['slide' => null, 'element' => null, 'kind' => 'unsupported', 'message' => 'Pictures were not imported because asset storage is not available.'];
            $result->media = [];

            return;
        }
        $store = self::ASSET_STORE;
        $result->withAssets(function (string $bytes, string $mime, string $name) use ($store, $user, $project): ?int {
            try {
                return (int) $store::storeBytes($project, $user, $bytes, $name, $mime)->id;
            } catch (Throwable) {
                return null;
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $els
     * @param  array<string, string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function remapLinks(array $els, array $ids): array
    {
        $map = function (?string $href) use ($ids): ?string {
            if ($href !== null && str_starts_with($href, '#slide:')) {
                $old = substr($href, 7);

                return isset($ids[$old]) ? '#slide:'.$ids[$old] : null;
            }

            return $href;
        };
        $walk = function (array $node) use (&$walk, $map): array {
            if (($node['type'] ?? null) === 'text' && isset($node['marks'])) {
                $marks = [];
                foreach ($node['marks'] as $m) {
                    if (($m['type'] ?? null) === 'link') {
                        $h = $map($m['attrs']['href'] ?? null);
                        if ($h === null) {
                            continue;
                        }
                        $m['attrs']['href'] = $h;
                    }
                    $marks[] = $m;
                }
                $node['marks'] = $marks;
                if ($marks === []) {
                    unset($node['marks']);
                }
            }
            if (isset($node['content']) && is_array($node['content'])) {
                $node['content'] = array_map($walk, $node['content']);
            }

            return $node;
        };
        foreach ($els as &$el) {
            if (isset($el['link'])) {
                $h = $map($el['link']);
                if ($h === null) {
                    unset($el['link']);
                } else {
                    $el['link'] = $h;
                }
            }
            if (isset($el['doc']) && is_array($el['doc'])) {
                $el['doc'] = $walk($el['doc']);
            }
        }
        unset($el);

        return $els;
    }
}
