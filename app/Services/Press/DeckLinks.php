<?php

namespace App\Services\Press;

use App\Models\Deck;
use App\Models\DeckComment;
use App\Models\Scopes\DeckAccessScope;
use App\Models\Slide;

/**
 * Where an e-mail or notification should send a person to open a deck. EA-4 E-07: straight to the editor
 * (`/decks/{deck}`, with `?slide=` when a slide is meant), never through the pre-R-40 redirect. R3-09: `&comment=` names a
 * comment thread; the editor opens its comments panel on that thread.
 */
class DeckLinks
{
    public static function editor(Deck $deck, ?int $slideId = null, ?int $commentId = null): string
    {
        return route('press.editor', self::params($deck, $slideId, $commentId));
    }

    /** The same place as a path, for the in-app notification centre. */
    public static function editorPath(Deck $deck, ?int $slideId = null, ?int $commentId = null): string
    {
        return route('press.editor', self::params($deck, $slideId, $commentId), false);
    }

    /** @return array<string, int> */
    private static function params(Deck $deck, ?int $slideId, ?int $commentId = null): array
    {
        $params = ['deck' => (int) $deck->id];
        if ($slideId !== null && DeckAccessScope::without(fn () => Slide::where('deck_id', $deck->id)->whereKey($slideId)->exists())) {
            $params['slide'] = $slideId;
        }
        if ($commentId !== null && DeckComment::where('deck_id', $deck->id)->whereKey($commentId)->exists()) {
            $params['comment'] = $commentId;
        }

        return $params;
    }
}
