<?php

namespace Tests\Feature\Press;

use App\Models\Asset;
use App\Models\Deck;
use App\Models\DeckExport;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Features;
use Tests\TestCase;

/**
 * EA-2 (D-02): deleting an account or a team deletes the files of what was deleted, not only the rows; files of
 * projects handed over to a team's owner stay.
 */
class PurgedFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.asset_upload_disk' => 'local']);
    }

    /** A project in the team with one asset file and one deck with an export file. @return array{0: Project, 1: Deck, 2: DeckExport} */
    private function projectWithFiles(Team $team, User $creator, string $tag, ?User $exporter = null): array
    {
        $project = Project::withoutGlobalScopes()->create(['user_id' => $creator->id, 'team_id' => $team->id, 'name' => "P {$tag}", 'slug' => "p-{$tag}"]);
        $path = "projects/{$project->id}/assets/{$tag}.png";
        Storage::disk('local')->put($path, 'png');
        Storage::disk('local')->put("projects/{$project->id}/assets/{$tag}-web.webp", 'webp');
        Asset::withoutGlobalScopes()->create([
            'project_id' => $project->id, 'uploaded_by' => $creator->id, 'disk' => 'local', 'path' => $path, 'original_name' => "{$tag}.png",
            'mime_type' => 'image/png', 'size' => 3, 'kind' => 'image',
        ]);
        $deck = Deck::withoutGlobalScopes()->create(['project_id' => $project->id, 'user_id' => $creator->id, 'title' => "Deck {$tag}", 'sort_order' => 0, 'w' => 1920, 'h' => 1080]);
        $exportPath = "press/exports/{$tag}.pdf";
        Storage::disk('local')->put($exportPath, '%PDF');
        $export = DeckExport::create([
            'deck_id' => $deck->id, 'user_id' => ($exporter ?? $creator)->id, 'format' => 'pdf', 'status' => 'done', 'options' => [],
            'disk' => 'local', 'path' => $exportPath, 'size' => 4, 'expires_at' => now()->addDay(),
        ]);

        return [$project, $deck, $export];
    }

    public function test_deleting_a_team_deletes_its_projects_files_and_exports_and_nothing_else(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->create(['name' => 'Gone', 'personal_team' => false]);
        [$gone] = $this->projectWithFiles($team, $owner, 'gone');
        [$kept] = $this->projectWithFiles($owner->personalTeam(), $owner, 'kept');

        $this->actingAs($owner)->delete('/teams/'.$team->id);

        $this->assertNull($team->fresh());
        $this->assertSame([], Storage::disk('local')->allFiles("projects/{$gone->id}"));
        $this->assertFalse(Storage::disk('local')->directoryExists("projects/{$gone->id}"));
        $this->assertFalse(Storage::disk('local')->exists('press/exports/gone.pdf'));

        $this->assertTrue(Storage::disk('local')->exists("projects/{$kept->id}/assets/kept.png"));
        $this->assertTrue(Storage::disk('local')->exists('press/exports/kept.pdf'));
    }

    public function test_deleting_an_account_deletes_owned_teams_files_and_own_exports_but_handed_over_projects_keep_theirs(): void
    {
        if (! Features::hasAccountDeletionFeatures()) {
            $this->markTestSkipped('Account deletion is not enabled.');
        }

        $leaver = User::factory()->withPersonalTeam()->create();
        $boss = User::factory()->withPersonalTeam()->create();
        $shared = $boss->ownedTeams()->create(['name' => 'Shared', 'personal_team' => false]);
        $shared->users()->attach($leaver, ['role' => 'editor']);

        [$own] = $this->projectWithFiles($leaver->personalTeam(), $leaver, 'own');
        // The leaver made the shared team's workspace project: it passes to the team owner with its files.
        [$handed, $handedDeck] = $this->projectWithFiles($shared, $leaver, 'handed');
        // The leaver's own export of a deck that stays.
        $mine = DeckExport::create([
            'deck_id' => $handedDeck->id, 'user_id' => $leaver->id, 'format' => 'pdf', 'status' => 'done', 'options' => [],
            'disk' => 'local', 'path' => 'press/exports/leaver.pdf', 'size' => 4, 'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put('press/exports/leaver.pdf', '%PDF');
        // Another person's export of the same deck stays.
        $theirs = DeckExport::create([
            'deck_id' => $handedDeck->id, 'user_id' => $boss->id, 'format' => 'pdf', 'status' => 'done', 'options' => [],
            'disk' => 'local', 'path' => 'press/exports/boss.pdf', 'size' => 4, 'expires_at' => now()->addDay(),
        ]);
        Storage::disk('local')->put('press/exports/boss.pdf', '%PDF');
        DeckExport::whereKey(DeckExport::where('path', 'press/exports/handed.pdf')->value('id'))->update(['user_id' => $boss->id]);

        $this->actingAs($leaver)->delete('/user', ['password' => 'password']);

        $this->assertNull($leaver->fresh());

        $this->assertFalse(Storage::disk('local')->directoryExists("projects/{$own->id}"));
        $this->assertFalse(Storage::disk('local')->exists('press/exports/own.pdf'));

        $this->assertSame($boss->id, (int) Project::withoutGlobalScopes()->find($handed->id)->user_id);
        $this->assertTrue(Storage::disk('local')->exists("projects/{$handed->id}/assets/handed.png"));
        $this->assertTrue(Storage::disk('local')->exists("projects/{$handed->id}/assets/handed-web.webp"));
        $this->assertTrue(Storage::disk('local')->exists('press/exports/handed.pdf'));
        $this->assertTrue(Storage::disk('local')->exists('press/exports/boss.pdf'));
        $this->assertNotNull($theirs->fresh());

        $this->assertNull($mine->fresh());
        $this->assertFalse(Storage::disk('local')->exists('press/exports/leaver.pdf'));
    }
}
