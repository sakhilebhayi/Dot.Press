<?php

namespace Tests\Feature\Press\Performance;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * EA-5 (audit P-05): every person-reference foreign key has a leading index, so deleting a person does not scan these
 * tables inside the write lock, and the team storage quota is answered from an index alone.
 */
class ForeignKeyIndexTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    public function test_person_foreign_keys_are_indexed(): void
    {
        $expected = [
            'projects' => ['user_id'], 'assets' => ['uploaded_by'], 'deck_changes' => ['user_id'], 'deck_versions' => ['user_id'],
            'deck_activity' => ['user_id'], 'deck_comments' => ['user_id', 'resolved_by'], 'deck_reviews' => ['reviewer_id', 'requested_by'],
            'deck_presence' => ['user_id'], 'deck_user' => ['user_id'], 'deck_shares' => ['invited_by'], 'themes' => ['user_id'],
            'layouts' => ['user_id'], 'present_sessions' => ['user_id'], 'dependency_patch_proposals' => ['reviewed_by'],
        ];

        foreach ($expected as $table => $columns) {
            $leading = collect(Schema::getIndexes($table))->map(fn (array $index) => $index['columns'][0])->all();
            foreach ($columns as $column) {
                $this->assertContains($column, $leading, "{$table}.{$column} has no leading index");
            }
        }
    }

    public function test_every_foreign_key_of_these_tables_has_a_leading_index(): void
    {
        foreach (['projects', 'assets', 'deck_changes', 'deck_versions', 'deck_activity', 'deck_comments', 'deck_reviews', 'deck_presence', 'deck_user', 'deck_shares', 'themes', 'layouts', 'present_sessions', 'dependency_patch_proposals'] as $table) {
            $leading = collect(Schema::getIndexes($table))->map(fn (array $index) => $index['columns'][0])->all();
            foreach (Schema::getForeignKeys($table) as $fk) {
                $this->assertContains($fk['columns'][0], $leading, "{$table}.{$fk['columns'][0]} has no leading index");
            }
        }
    }

    public function test_the_storage_quota_sum_reads_only_indexes(): void
    {
        $this->assertTrue(Schema::hasIndex('assets', 'ea5_assets_project_id_size_index'));
        if (! $this->onSqlite()) {
            return; // the wording of the plan below is SQLite's
        }
        $plan = collect(DB::select('explain query plan select sum(size) from assets where project_id in (select id from projects where team_id = 1)'))
            ->pluck('detail')->implode("\n");

        $this->assertStringContainsString('COVERING INDEX ea5_assets_project_id_size_index', $plan);

        // EA-8 R2-04: the per-owner sum, as StorageQuota::usedBytes builds it, reads indexes only.
        $sql = DB::table('assets')->whereIn('project_id', DB::table('projects')->select('id')->whereIn('team_id',
            DB::table('teams')->select('id')->whereIn('user_id', DB::table('teams')->select('user_id')->where('id', 1))));
        $plan = collect(DB::select('explain query plan '.$sql->selectRaw('sum(size)')->toSql(), $sql->getBindings()))->pluck('detail')->implode("\n");
        $this->assertStringContainsString('COVERING INDEX ea5_assets_project_id_size_index', $plan);
        $this->assertStringNotContainsString('SCAN assets', $plan);
        $this->assertStringNotContainsString('SCAN projects', $plan);
    }
}
