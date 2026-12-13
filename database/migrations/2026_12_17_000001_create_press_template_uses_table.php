<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: which built-in decks a person last started a presentation from, in which company, for
 * the "Recently used" row of the New sheet. One row per person, company and template, moved forward on each use. Kept
 * apart from deck_activity, whose rows go with their deck.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('press_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('template', 60);
            $table->timestamp('used_at');
            $table->unique(['user_id', 'team_id', 'template']);
            $table->index(['user_id', 'team_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('press_template_uses');
    }
};
