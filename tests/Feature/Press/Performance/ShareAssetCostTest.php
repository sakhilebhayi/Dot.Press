<?php

namespace Tests\Feature\Press\Performance;

use App\Models\Asset;
use App\Models\Deck;
use App\Models\Slide;
use App\Services\Press\DeckAccess;
use App\Services\Press\OpApplier;
use App\Services\Press\PresentPayload;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Press\AssetsFixtures;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5, X-04: a share link's picture requests no longer decode the whole deck each time. The set of pictures a guest
 * may fetch is computed from the stored rows without Slide models, and kept per deck revision.
 */
class ShareAssetCostTest extends TestCase
{
    use AssetsFixtures;
    use KnowsTheDatabase;
    use RefreshDatabase;

    private Deck $deck;

    private string $token;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAssets();

        foreach (['visible', 'poster', 'bg', 'hidden', 'theme', 'unused', 'stringid'] as $i => $name) {
            $this->ids[$name] = (int) $this->upload($this->owner, $this->jpegBytes(20 + $i, 20), "{$name}.jpg")->assertCreated()->json('asset.id');
        }

        $this->token = Str::random(40);
        $this->deck = Deck::create(['project_id' => $this->project->id, 'user_id' => $this->owner->id, 'title' => 'Shared', 'sort_order' => 0,
            'theme' => ['bgImage' => ['asset' => $this->ids['theme']]]]);
        $this->deck->forceFill(['visibility' => 'link', 'share_token' => $this->token])->save();

        $img = fn (string $id, int $asset) => ['id' => $id, 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => ['asset' => $asset]];
        Slide::create(['deck_id' => $this->deck->id, 'sort_order' => 0, 'els' => [$img('a', $this->ids['visible'])], 'bg' => ['img' => ['asset' => $this->ids['bg']]]]);
        Slide::create(['deck_id' => $this->deck->id, 'sort_order' => 1, 'els' => [['id' => 'v', 'type' => 'video', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'src' => ['url' => 'https://x.test/v.mp4'], 'poster' => ['asset' => $this->ids['poster']]]]]);
        Slide::create(['deck_id' => $this->deck->id, 'sort_order' => 2, 'hidden' => true, 'els' => [$img('h', $this->ids['hidden'])]]);
        // An `asset` key outside src/poster/bg.img is not a picture the slide shows; a numeric string id is.
        Slide::create(['deck_id' => $this->deck->id, 'sort_order' => 3, 'els' => [['id' => 'n', 'type' => 'shape', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'meta' => ['asset' => $this->ids['unused']]], array_merge($img('s', 0), ['src' => ['asset' => (string) $this->ids['stringid']]])]]);
        for ($i = 0; $i < 30; $i++) {
            Slide::create(['deck_id' => $this->deck->id, 'sort_order' => 10 + $i, 'title' => "Plain {$i}", 'els' => [['id' => 't'.$i, 'type' => 'shape', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]]);
        }
        $this->deck->refresh();
    }

    /** The R-40 computation this replaces: decode every slide, drop hidden ones. */
    private function decodedIds(Deck $deck): array
    {
        $slides = array_filter(PresentPayload::slides($deck, notes: false), fn (array $slide): bool => ! $slide['hidden']);
        $ids = array_values(array_unique([...PresentPayload::assetIds($slides), ...DeckAccess::assetIdsIn($deck->theme ?? [])]));
        sort($ids);

        return $ids;
    }

    public function test_the_guest_set_is_the_same_as_decoding_the_whole_deck(): void
    {
        $fast = PresentPayload::guestAssetIds($this->deck);
        sort($fast);

        $this->assertSame($this->decodedIds($this->deck), $fast);
        foreach (['visible', 'poster', 'bg', 'theme', 'stringid'] as $name) {
            $this->assertContains($this->ids[$name], $fast, $name);
        }
        $this->assertNotContains($this->ids['hidden'], $fast);
        $this->assertNotContains($this->ids['unused'], $fast);
    }

    public function test_served_and_refused_pictures_are_unchanged(): void
    {
        foreach (['visible', 'poster', 'bg', 'theme', 'stringid'] as $name) {
            $this->get("/s/{$this->token}/asset/{$this->ids[$name]}")->assertOk();
        }
        foreach (['hidden', 'unused'] as $name) {
            $this->get("/s/{$this->token}/asset/{$this->ids[$name]}")->assertNotFound();
        }
    }

    public function test_a_picture_request_reads_no_slide_models_and_the_next_one_reads_no_slides_at_all(): void
    {
        $queries = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$queries): void {
            $queries[] = self::plainSql($q->sql);
        });
        $slideQueries = function () use (&$queries): array {
            return array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'from "slides"')));
        };

        $this->get("/s/{$this->token}/asset/{$this->ids['visible']}")->assertOk();
        $first = $slideQueries();
        $this->assertCount(1, $first);
        $this->assertStringNotContainsString('select *', $first[0]);
        $this->assertStringNotContainsString('"notes"', $first[0]);

        $queries = [];
        $this->get("/s/{$this->token}/asset/{$this->ids['bg']}")->assertOk();
        $this->assertSame([], $slideQueries());
    }

    public function test_an_edit_that_hides_a_slide_takes_its_pictures_away_at_once(): void
    {
        $this->get("/s/{$this->token}/asset/{$this->ids['visible']}")->assertOk();

        $first = Slide::where('deck_id', $this->deck->id)->orderBy('sort_order')->first();
        app(OpApplier::class)->apply($this->deck, $this->owner, 't', 'k-'.Str::uuid(), [['op' => 'slide.set', 'id' => $first->id, 'hidden' => true]]);

        $this->assertTrue((bool) $first->fresh()->hidden);
        $this->get("/s/{$this->token}/asset/{$this->ids['visible']}")->assertNotFound();
    }

    public function test_a_new_share_token_does_not_reuse_the_old_answer(): void
    {
        $this->get("/s/{$this->token}/asset/{$this->ids['visible']}")->assertOk();
        // Change the deck under the old stamp's rev (a direct write), then move the link: the token is in the stamp.
        Slide::where('deck_id', $this->deck->id)->where('sort_order', 0)->first()->forceFill(['hidden' => true])->save();
        $new = Str::random(40);
        Deck::withoutGlobalScopes()->whereKey($this->deck->id)->update(['share_token' => $new]);

        $this->get("/s/{$new}/asset/{$this->ids['visible']}")->assertNotFound();
    }
}
