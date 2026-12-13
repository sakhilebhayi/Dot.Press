<?php

namespace Tests\Feature\Press;

use App\Models\User;
use App\Services\Press\TemplateLibrary;
use App\Services\Press\TemplateUses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Connected template library T5 in Press: every slide of a template for the preview before anything is made, and the
 * templates a person last started from, per company, for the "Recently used" row.
 */
class TemplateDiscoveryTest extends TestCase
{
    use AssetsFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAssets();
    }

    public function test_the_preview_is_every_slide_the_template_makes_and_makes_nothing(): void
    {
        $key = TemplateLibrary::keys()[0];
        $built = TemplateLibrary::build($key);

        $res = $this->actingAs($this->owner)->getJson("/api/templates/{$key}/slides")->assertOk()
            ->assertJsonPath('key', $key)->assertJsonPath('w', 1920)->assertJsonPath('h', 1080);

        $this->assertCount(count($built['slides']), $res->json('slides'));
        $this->assertSame(array_column($built['slides'], 'title'), array_column($res->json('slides'), 'title'));
        $this->assertSame($built['sections'], $res->json('sections'));
        $this->assertNotEmpty($res->json('theme_data'));
        $this->assertSame(0, DB::table('decks')->count());
    }

    public function test_every_template_has_a_preview_and_an_unknown_one_is_not_found(): void
    {
        foreach (TemplateLibrary::keys() as $key) {
            $this->assertNotEmpty($this->actingAs($this->owner)->getJson("/api/templates/{$key}/slides")->assertOk()->json('slides'), $key);
        }

        $this->actingAs($this->owner)->getJson('/api/templates/no-such-deck/slides')->assertNotFound();
    }

    public function test_the_preview_needs_a_signed_in_person(): void
    {
        $this->getJson('/api/templates/'.TemplateLibrary::keys()[0].'/slides')->assertUnauthorized();
    }

    public function test_starting_from_a_template_puts_it_first_in_recently_used_for_that_person_and_company(): void
    {
        [$first, $second] = array_slice(TemplateLibrary::keys(), 0, 2);

        $this->actingAs($this->owner)->getJson('/api/templates')->assertOk()->assertJsonPath('recent', []);

        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'One', 'template' => $first])->assertCreated();
        $this->travel(1)->minutes();
        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'Two', 'template' => $second])->assertCreated();
        $this->travel(1)->minutes();
        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'Three', 'template' => $first])->assertCreated();
        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'Blank'])->assertCreated();
        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'Odd', 'template' => 'no-such-deck'])->assertCreated();

        $this->actingAs($this->owner)->getJson('/api/templates')->assertJsonPath('recent', [$first, $second]);
        $this->assertSame(2, DB::table('press_template_uses')->count());

        // Someone else in the company has their own list.
        $editor = $this->memberWithRole('editor');
        $this->actingAs($editor)->getJson('/api/templates')->assertJsonPath('recent', []);
    }

    public function test_recently_used_outlives_the_deck_and_drops_a_template_no_longer_offered(): void
    {
        $key = TemplateLibrary::keys()[0];
        $deck = $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'One', 'template' => $key])->assertCreated()->json('id');

        DB::table('decks')->where('id', $deck)->delete();
        $this->actingAs($this->owner)->getJson('/api/templates')->assertJsonPath('recent', [$key]);

        DB::table('press_template_uses')->insert(['user_id' => $this->owner->id, 'team_id' => $this->owner->current_team_id, 'template' => 'withdrawn-deck', 'used_at' => now()->addMinute()]);
        $this->assertSame([$key], app(TemplateUses::class)->recent($this->owner->id, $this->owner->current_team_id));
        $this->assertSame([], app(TemplateUses::class)->recent($this->owner->id, null));
    }

    public function test_recently_used_is_per_company(): void
    {
        $key = TemplateLibrary::keys()[0];
        $this->actingAs($this->owner)->postJson('/api/decks', ['title' => 'One', 'template' => $key])->assertCreated();

        $other = User::factory()->withPersonalTeam()->create();
        $this->owner->currentTeam->users()->attach($other, ['role' => 'editor']);
        $this->actingAs($other)->getJson('/api/templates')->assertJsonPath('recent', []);

        $this->assertSame([$key], app(TemplateUses::class)->recent($this->owner->id, $this->owner->current_team_id));
        $this->assertSame([], app(TemplateUses::class)->recent($this->owner->id, $other->current_team_id));
    }
}
