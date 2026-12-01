<?php

namespace Tests\Feature\Press\Performance;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * EA-5 (audit P-05): every person-reference foreign key has a leading index, so deleting a person does not scan these
 * tables inside the write lock, and the team storage quota is answered from an index alone.
 */
class ForeignKeyIndexTest extends TestCase
{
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
        $plan = collect(DB::select('explain query plan select sum(size) from assets where project_id in (select id from projects where team_id = 1)'))
            ->pluck('detail')->implode("\n");

        $this->assertStringContainsString('COVERING INDEX assets_project_id_size_index', $plan);
    }
}
