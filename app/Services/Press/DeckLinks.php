<?php

namespace App\Services\Press;

use App\Models\Deck;
use App\Models\Scopes\DeckAccessScope;
use App\Models\Slide;

/**
 * Where an e-mail or notification should send a person to open a deck. EA-4 E-07: straight to the editor
 * (`/decks/{deck}`, with `?slide=` when a slide is meant), never through the pre-R-40 redirect.
 */
class DeckLinks
{
    public static function editor(Deck $deck, ?int $slideId = null): string
    {
        return route('press.editor', self::params($deck, $slideId));
    }

    /** The same place as a path, for the in-app notification centre. */
    public static function editorPath(Deck $deck, ?int $slideId = null): string
    {
        return route('press.editor', self::params($deck, $slideId), false);
    }

    /** @return array<string, int> */
    private static function params(Deck $deck, ?int $slideId): array
    {
        $params = ['deck' => (int) $deck->id];
        if ($slideId !== null && DeckAccessScope::without(fn () => Slide::where('deck_id', $deck->id)->whereKey($slideId)->exists())) {
            $params['slide'] = $slideId;
        }

        return $params;
    }
}
