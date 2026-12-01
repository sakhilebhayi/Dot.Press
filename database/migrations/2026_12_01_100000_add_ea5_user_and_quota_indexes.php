<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-5 (audit P-05): the foreign keys the R-40 index pass left without a leading index. SQLite does not index a foreign
 * key by itself, so deleting a person (a cascade or "set null" on each of these tables) scanned every one of them in
 * full, inside the write lock, and the change log, activity and version tables only grow. Additive only: each index is
 * created when it is missing and its columns exist, under its own name, so it never clashes with one made by hand.
 *
 * assets(project_id, size) also answers the per-team storage quota (StorageQuota::usedBytes) from the index alone.
 * deck_presence.slide_id is left out on purpose: it has no foreign key, and presence is written several times a second.
 */
return new class extends Migration
{
    /** @return array<string, list<array{name: string, columns: list<string>}>> */
    private function indexes(): array
    {
        return [
            'projects' => [['name' => 'projects_user_id_index', 'columns' => ['user_id']]],
            'assets' => [
                ['name' => 'assets_uploaded_by_index', 'columns' => ['uploaded_by']],
                ['name' => 'assets_project_id_size_index', 'columns' => ['project_id', 'size']],
            ],
            'deck_changes' => [['name' => 'deck_changes_user_id_index', 'columns' => ['user_id']]],
            'deck_versions' => [['name' => 'deck_versions_user_id_index', 'columns' => ['user_id']]],
            'deck_activity' => [['name' => 'deck_activity_user_id_index', 'columns' => ['user_id']]],
            'deck_comments' => [
                ['name' => 'deck_comments_user_id_index', 'columns' => ['user_id']],
                ['name' => 'deck_comments_resolved_by_index', 'columns' => ['resolved_by']],
            ],
            'deck_reviews' => [
                ['name' => 'deck_reviews_reviewer_id_index', 'columns' => ['reviewer_id']],
                ['name' => 'deck_reviews_requested_by_index', 'columns' => ['requested_by']],
            ],
            'deck_presence' => [['name' => 'deck_presence_user_id_index', 'columns' => ['user_id']]],
            'deck_user' => [['name' => 'deck_user_user_id_index', 'columns' => ['user_id']]],
            'deck_shares' => [['name' => 'deck_shares_invited_by_index', 'columns' => ['invited_by']]],
            'themes' => [['name' => 'themes_user_id_index', 'columns' => ['user_id']]],
            'layouts' => [['name' => 'layouts_user_id_index', 'columns' => ['user_id']]],
            // Starting a session ends the person's open one on the deck and drops their day-old rows.
            'present_sessions' => [['name' => 'present_sessions_user_id_deck_id_index', 'columns' => ['user_id', 'deck_id']]],
            'dependency_patch_proposals' => [['name' => 'dependency_patch_proposals_reviewed_by_index', 'columns' => ['reviewed_by']]],
        ];
    }

    public function up(): void
    {
        foreach ($this->indexes() as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $index) {
                if (Schema::hasIndex($table, $index['name']) || Schema::hasIndex($table, $index['columns']) || ! Schema::hasColumns($table, $index['columns'])) {
                    continue;
                }
                Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                    $blueprint->index($index['columns'], $index['name']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $index) {
                if (Schema::hasIndex($table, $index['name'])) {
                    Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                        $blueprint->dropIndex($index['name']);
                    });
                }
            }
        }
    }
};
