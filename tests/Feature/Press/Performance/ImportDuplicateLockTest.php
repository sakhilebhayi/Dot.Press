<?php

namespace Tests\Feature\Press\Performance;

use App\Models\Deck;
use App\Models\Project;
use App\Models\Slide;
use App\Models\User;
use App\Services\Press\DeckCloner;
use App\Services\Press\Import\ImportedDeckBuilder;
use App\Services\Press\Import\ImportResult;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-8 R2-05: a PPTX import and a deck duplicate prepare every slide row (sanitising, link remapping, JSON encoding)
 * before the write transaction, and inside it only create the deck, insert the rows in bulk and fill in the new ids of
 * the slides that link to other slides. The SQLite write lock is then held for a handful of statements, not 2 x N.
 */
class ImportDuplicateLockTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private const SLIDES = 250;

    /** @var list<string> */
    private array $inside = [];

    private int $level = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase wraps the test in a transaction, so the code's own transaction is level 2.
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $e): void {
            $this->level = $e->connection->transactionLevel();
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $e): void {
            $this->level = $e->connection->transactionLevel();
        });
        DB::listen(function ($query): void {
            if ($this->level >= 2) {
                $this->inside[] = self::plainSql($query->sql);
            }
        });
    }

    private function text(string $id, string $href): array
    {
        return ['id' => $id, 'type' => 'text', 'x' => 10, 'y' => 10, 'w' => 400, 'h' => 80, 'doc' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Go', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]]]],
        ]]];
    }

    private function shape(string $id, string $link): array
    {
        return ['id' => $id, 'type' => 'shape', 'kind' => 'rect', 'x' => 100, 'y' => 100, 'w' => 200, 'h' => 100, 'fill' => '#2563eb', 'link' => $link];
    }

    /** @return list<string> */
    private function slideInserts(): array
    {
        return array_values(array_filter($this->inside, fn (string $sql) => str_starts_with(strtolower($sql), 'insert into "slides"')));
    }

    public function test_an_import_writes_the_slides_in_bulk_and_remaps_links_to_the_new_ids(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $slides = [];
        for ($i = 0; $i < self::SLIDES; $i++) {
            $els = [['id' => 'b'.$i, 'type' => 'shape', 'kind' => 'rect', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'fill' => '#ffffff']];
            if ($i % 50 === 0) {
                $els[] = $this->shape('next'.$i, '#slide:pp'.($i + 1));
                $els[] = $this->text('home'.$i, '#slide:pp0');
                $els[] = $this->shape('gone'.$i, '#slide:not-a-slide');
            }
            $slides[] = ['id' => 'pp'.$i, 'title' => 'Slide '.($i + 1), 'notes' => 'n'.$i, 'els' => $els];
        }
        $result = new ImportResult(['title' => 'Imported presentation', 'w' => 1920, 'h' => 1080], $slides);

        Project::workspaceOf($user->currentTeam->id, $user); // made once in a team's life, in its own short transaction
        $this->inside = [];
        $deck = ImportedDeckBuilder::build($user, $result, 'Board.pptx')['deck'];

        $this->assertCount((int) ceil(self::SLIDES / 100), $this->slideInserts(), 'the slides go in as bulk inserts');
        $this->assertLessThanOrEqual(5 + (int) ceil(self::SLIDES / 100) + 5, count($this->inside), 'only a handful of statements hold the write lock');

        $stored = Slide::withoutGlobalScopes()->where('deck_id', $deck->id)->orderBy('sort_order')->get();
        $this->assertCount(self::SLIDES, $stored);
        $this->assertSame('Board', $deck->title);
        $this->assertSame(range(0, self::SLIDES - 1), $stored->pluck('sort_order')->all());
        $this->assertSame('n7', $stored[7]->notes);
        $this->assertSame($stored->pluck('id')->sort()->values()->all(), $stored->pluck('id')->all(), 'ids follow the slide order');

        $first = $stored[0]->els;
        $this->assertSame('#slide:'.$stored[1]->id, collect($first)->firstWhere('id', 'next0')['link']);
        $this->assertSame('#slide:'.$stored[0]->id, collect($stored[50]->els)->firstWhere('id', 'home50')['doc']['content'][0]['content'][0]['marks'][0]['attrs']['href']);
        $this->assertArrayNotHasKey('link', collect($first)->firstWhere('id', 'gone0'), 'a link to a slide that is not in the file is dropped');
        foreach ($stored as $slide) {
            $this->assertStringNotContainsString('#slide:imp', json_encode($slide->els), 'no placeholder is left behind');
        }
    }

    public function test_a_duplicate_writes_the_slides_in_bulk_and_points_links_at_the_copies(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $project = Project::create(['user_id' => $user->id, 'team_id' => $user->currentTeam->id, 'name' => 'P', 'slug' => 'p']);
        $deck = Deck::create(['project_id' => $project->id, 'user_id' => $user->id, 'title' => 'Source', 'sort_order' => 0]);
        $ids = [];
        for ($i = 0; $i < self::SLIDES; $i++) {
            $ids[] = Slide::create(['deck_id' => $deck->id, 'title' => 'S'.$i, 'sort_order' => $i, 'els' => [], 'bg' => '#101010', 'hidden' => $i === 3])->id;
        }
        Slide::whereKey($ids[0])->first()->forceFill(['els' => [
            $this->shape('a', '#slide:'.$ids[2]),
            $this->text('b', '#slide:'.$ids[1]),
            $this->shape('c', '#slide:999999'),
        ]])->save();

        $this->inside = [];
        $copy = app(DeckCloner::class)->duplicate($deck->refresh(), $user);

        $this->assertCount((int) ceil(self::SLIDES / 100), $this->slideInserts(), 'the slides go in as bulk inserts');
        $this->assertLessThanOrEqual(5 + (int) ceil(self::SLIDES / 100) + 3, count($this->inside), 'only a handful of statements hold the write lock');

        $copies = Slide::withoutGlobalScopes()->where('deck_id', $copy->id)->orderBy('sort_order')->get();
        $this->assertCount(self::SLIDES, $copies);
        $this->assertSame('#101010', $copies[5]->bg);
        $this->assertTrue($copies[3]->hidden);
        $this->assertSame(0, $copies[0]->revision);
        $els = collect($copies[0]->els);
        $this->assertSame('#slide:'.$copies[2]->id, $els->firstWhere('id', 'a')['link']);
        $this->assertSame('#slide:'.$copies[1]->id, $els->firstWhere('id', 'b')['doc']['content'][0]['content'][0]['marks'][0]['attrs']['href']);
        $this->assertSame('#slide:999999', $els->firstWhere('id', 'c')['link'], 'a link outside the deck is left as it was');
        $this->assertSame('#slide:'.$ids[2], Slide::find($ids[0])->els[0]['link'], 'the source is untouched');
    }
}
