<?php

namespace App\Services\Press;

use Illuminate\Support\Facades\DB;

/**
 * "Recently used" in the New sheet (connected template library T5): the built-in decks a person last started a
 * presentation from, per company. Read back through the library, so a template withdrawn since drops out.
 */
class TemplateUses
{
    public const SHOWN = 4;

    public function record(int $userId, int $teamId, string $template): void
    {
        if (TemplateLibrary::find($template) === null) {
            return;
        }

        DB::table('press_template_uses')->upsert(
            [['user_id' => $userId, 'team_id' => $teamId, 'template' => $template, 'used_at' => now()]],
            ['user_id', 'team_id', 'template'],
            ['used_at'],
        );
    }

    /** @return list<string> template keys, most recent first */
    public function recent(int $userId, ?int $teamId): array
    {
        if ($teamId === null) {
            return [];
        }

        return DB::table('press_template_uses')->where('user_id', $userId)->where('team_id', $teamId)
            ->orderByDesc('used_at')->orderByDesc('id')->limit(self::SHOWN * 3)->pluck('template')
            ->filter(fn (string $key): bool => TemplateLibrary::find($key) !== null)
            ->take(self::SHOWN)->values()->all();
    }
}
