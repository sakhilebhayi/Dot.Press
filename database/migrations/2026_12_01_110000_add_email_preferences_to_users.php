<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 E-03: which optional emails a person wants. Additive and on by default, so nobody's mail changes until they choose:
 * comments and mentions, review requests and decisions, and decks shared with them. Security and account mail (sign-in
 * codes, password resets, team invitations) is not optional and has no column. The in-app notifications are kept either way.
 */
return new class extends Migration
{
    private const COLUMNS = ['email_mentions', 'email_reviews', 'email_shares'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->boolean($column)->default(true);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
