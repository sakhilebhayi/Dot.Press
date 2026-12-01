<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-8 (R2-10): the change-log prune (ChangeLogPruner) starts with `select distinct deck_id from deck_changes where
 * created_at < ?`, which had no index and so read the whole log once an hour (inline housekeeping). A covering
 * (created_at, deck_id) index answers it from the index alone; the per-deck steps after it already use
 * deck_changes(deck_id, id).
 *
 * Additive and owned by name: created only when deck_changes has no index on these columns yet, under the `ea8_` name
 * nothing else uses, and `down()` drops only that name, never an index that was there before.
 */
return new class extends Migration
{
    private const TABLE = 'deck_changes';

    private const NAME = 'ea8_deck_changes_created_at_deck_id_index';

    private const COLUMNS = ['created_at', 'deck_id'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumns(self::TABLE, self::COLUMNS)) {
            return;
        }
        if (Schema::hasIndex(self::TABLE, self::NAME) || Schema::hasIndex(self::TABLE, self::COLUMNS)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(self::COLUMNS, self::NAME);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, self::NAME)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropIndex(self::NAME);
            });
        }
    }
};
