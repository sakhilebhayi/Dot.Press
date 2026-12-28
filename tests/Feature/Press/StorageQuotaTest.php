<?php

namespace Tests\Feature\Press;

use App\Models\Asset;
use App\Models\Project;
use App\Models\User;
use App\Services\Press\Assets\AssetRejected;
use App\Services\Press\Assets\StorageQuota;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5, X-03: a team's uploads, import pictures and poster frames stop at the team's storage budget, with a clear 422,
 * and nothing is written to the disk for a refused file.
 */
class StorageQuotaTest extends TestCase
{
    use AssetsFixtures;
    use KnowsTheDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAssets();
        config(['press_export.font_dir' => storage_path('framework/testing/press-fonts')]);
    }

    /** Pretend the team already stores $bytes in another project. */
    private function alreadyUsed(int $bytes): void
    {
        $other = Project::create(['user_id' => $this->owner->id, 'team_id' => $this->owner->currentTeam->id, 'name' => 'Old', 'slug' => 'old']);
        Asset::create(['project_id' => $other->id, 'uploaded_by' => $this->owner->id, 'disk' => 'local', 'path' => 'x/old.mp4', 'original_name' => 'old.mp4', 'mime_type' => 'video/mp4', 'size' => $bytes, 'kind' => 'video', 'sha256' => str_repeat('a', 64)]);
    }

    public function test_the_default_quota_is_five_gigabytes_and_configurable(): void
    {
        $this->assertSame(5120, (int) config('press_perf.team_storage_quota_mb'));
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->assertSame(1048576, StorageQuota::quotaBytes());
    }

    public function test_an_upload_over_the_team_quota_is_refused_and_nothing_is_written(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576 - 1000);
        $bytes = $this->jpegBytes(400, 300);
        $this->assertGreaterThan(1000, strlen($bytes));

        $response = $this->upload($this->owner, $bytes, 'photo.jpg')->assertStatus(422);

        $this->assertStringContainsString('of their shared 1 MB of storage', $response->json('errors.file.0'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(1, Asset::count());
    }

    public function test_an_upload_that_fits_is_stored_and_counts_toward_the_quota(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $bytes = $this->jpegBytes(64, 48);

        $id = $this->upload($this->owner, $bytes, 'small.jpg')->assertCreated()->json('asset.id');

        $this->assertSame((int) Asset::find($id)->size, StorageQuota::usedByTeam($this->owner->currentTeam));
    }

    public function test_the_same_file_again_is_not_refused_because_it_costs_nothing(): void
    {
        $bytes = $this->jpegBytes(64, 48);
        $this->upload($this->owner, $bytes, 'a.jpg')->assertCreated();
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576);

        $this->upload($this->owner, $bytes, 'a.jpg')->assertOk()->assertJsonPath('deduplicated', true);
    }

    public function test_another_teams_usage_does_not_count(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $stranger = User::factory()->withPersonalTeam()->create();
        $project = Project::create(['user_id' => $stranger->id, 'team_id' => $stranger->currentTeam->id, 'name' => 'S', 'slug' => 's']);
        Asset::create(['project_id' => $project->id, 'uploaded_by' => $stranger->id, 'disk' => 'local', 'path' => 'y/big.mp4', 'original_name' => 'big.mp4', 'mime_type' => 'video/mp4', 'size' => 50 * 1048576, 'kind' => 'video', 'sha256' => str_repeat('b', 64)]);

        $this->upload($this->owner, $this->jpegBytes(64, 48), 'mine.jpg')->assertCreated();
    }

    public function test_a_zero_quota_means_no_limit(): void
    {
        config(['press_perf.team_storage_quota_mb' => 0]);
        $this->alreadyUsed(PHP_INT_MAX >> 8);

        $this->upload($this->owner, $this->jpegBytes(64, 48), 'free.jpg')->assertCreated();
    }

    public function test_a_poster_frame_over_the_quota_is_refused(): void
    {
        $video = $this->upload($this->owner, $this->mp4Bytes(), 'clip.mp4')->assertCreated()->json('asset.id');
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576);
        $before = Storage::disk('local')->allFiles();

        $this->actingAs($this->owner)->post("/api/assets/{$video}/poster", [
            'file' => UploadedFile::fake()->createWithContent('frame.jpg', $this->jpegBytes(320, 180)),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'storage'));

        $this->assertSame($before, Storage::disk('local')->allFiles());
    }

    public function test_an_import_into_a_full_team_is_refused_before_the_file_is_read(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576);
        $file = UploadedFile::fake()->createWithContent('Board.pptx', (string) file_get_contents(__DIR__.'/../../Fixtures/Press/python_pptx_basic.pptx'));

        $this->actingAs($this->owner)->post('/api/imports/pptx', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'storage'));
    }

    public function test_uploads_pause_when_the_disk_is_almost_full(): void
    {
        config(['press_perf.min_free_disk_mb' => PHP_INT_MAX >> 21]);

        $this->upload($this->owner, $this->jpegBytes(64, 48), 'x.jpg')->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'almost out of storage'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** EA-8 R2-04: a second team owned by the same person shares the allowance; making teams does not add space. */
    public function test_a_second_team_owned_by_the_same_person_shares_the_allowance(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576);
        $second = $this->owner->ownedTeams()->create(['name' => 'Second', 'personal_team' => false]);
        $this->owner->switchTeam($second);
        $project = Project::create(['user_id' => $this->owner->id, 'team_id' => $second->id, 'name' => 'New', 'slug' => 'new-'.uniqid()]);

        $this->assertSame(1048576, StorageQuota::usedByTeam($second));
        $this->expectException(AssetRejected::class);
        StorageQuota::assertRoomFor((int) $second->id, (int) $project->id, 10);
    }

    public function test_an_upload_into_a_second_team_is_refused_when_the_owner_is_full(): void
    {
        config(['press_perf.team_storage_quota_mb' => 1]);
        $this->alreadyUsed(1048576);
        $second = $this->owner->ownedTeams()->create(['name' => 'Second', 'personal_team' => false]);
        $this->owner->switchTeam($second);

        $file = UploadedFile::fake()->createWithContent('Board.pptx', (string) file_get_contents(__DIR__.'/../../Fixtures/Press/python_pptx_basic.pptx'));
        $this->actingAs($this->owner->fresh())->post('/api/imports/pptx', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'storage'));
    }

    public function test_teams_of_other_owners_do_not_count(): void
    {
        $this->alreadyUsed(500);
        $stranger = User::factory()->withPersonalTeam()->create();
        $theirs = Project::create(['user_id' => $stranger->id, 'team_id' => $stranger->currentTeam->id, 'name' => 'T', 'slug' => 'their-'.uniqid()]);
        Asset::create(['project_id' => $theirs->id, 'uploaded_by' => $stranger->id, 'disk' => 'local', 'path' => 'x/t.mp4', 'original_name' => 't.mp4', 'mime_type' => 'video/mp4', 'size' => 7000, 'kind' => 'video', 'sha256' => str_repeat('b', 64)]);

        // a team the owner merely belongs to is counted against ITS owner, not against this one
        $stranger->currentTeam->users()->attach($this->owner, ['role' => 'editor']);

        $this->assertSame(500, StorageQuota::usedByTeam($this->owner->currentTeam));
        $this->assertSame(7000, StorageQuota::usedByTeam($stranger->currentTeam));
    }

    public function test_the_usage_is_one_aggregate_query(): void
    {
        $this->alreadyUsed(10);
        $queries = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$queries): void {
            $queries[] = self::plainSql($q->sql);
        });

        $this->assertSame(10, StorageQuota::usedByTeam($this->owner->currentTeam));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('sum("size")', $queries[0]);
    }
}
