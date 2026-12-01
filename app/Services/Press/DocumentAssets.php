<?php

namespace App\Services\Press;

use App\Models\Asset;
use App\Models\Deck;
use App\Models\Project;
use App\Services\Press\Assets\AssetUrls;

/**
 * The `assets` map of the document answer (spec section 9): every asset the document points at, with a short-lived
 * signed delivery URL. The URL logic mirrors AssetController::deliveryUrl.
 *
 * The caller has already checked that the person may view the deck. The assets are looked up the way the player does
 * it (PresentPayload::assets): without the signed-in person's team scope, but only among the ids this deck's document
 * names and only in the projects of the deck's own team. A person the deck was shared with from outside the team
 * therefore sees the deck's pictures (S-04), and an id from another team simply does not appear.
 */
class DocumentAssets
{
    /**
     * @param  array{deck: array<string, mixed>, slides: list<array<string, mixed>>}  $document
     * @return array<int, array<string, mixed>>
     */
    public function forDocument(array $document, Deck $deck): array
    {
        $ids = [];
        $collect = function (mixed $node) use (&$ids): void {
            if (is_array($node) && isset($node['asset']) && is_numeric($node['asset'])) {
                $ids[] = (int) $node['asset'];
            }
        };

        $bg = $document['deck']['theme']['bg'] ?? null;
        $collect($bg['img'] ?? null);

        foreach ($document['slides'] as $slide) {
            $collect($slide['bg']['img'] ?? null);
            foreach ($slide['els'] ?? [] as $el) {
                $collect($el['src'] ?? null);
                $collect($el['poster'] ?? null);
            }
        }

        return $this->forIds($ids, $deck);
    }

    /**
     * The same map for asset ids already collected from the deck's document (the streamed document finds them
     * without decoding the slides).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function forIds(array $ids, Deck $deck): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $projects = Project::withoutGlobalScopes()
            ->where('team_id', Project::withoutGlobalScopes()->whereKey($deck->project_id)->value('team_id'))
            ->select('id');

        $assets = Asset::withoutGlobalScopes()->whereIn('project_id', $projects)->whereIn('id', $ids)->get();

        // A video's poster frame is its own asset; load them in one query instead of one per video.
        $posterIds = $assets->map(fn (Asset $a) => $a->kind === 'video' ? ($a->metadata['poster_asset_id'] ?? null) : null)->filter()->all();
        $posters = $posterIds === [] ? collect() : Asset::withoutGlobalScopes()
            ->whereIn('project_id', $projects)
            ->where('kind', 'poster')
            ->whereIn('id', $posterIds)
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($assets as $asset) {
            $out[$asset->id] = ['id' => $asset->id] + AssetUrls::documentEntry($asset, $posters->get($asset->metadata['poster_asset_id'] ?? 0));
        }

        return $out;
    }
}
