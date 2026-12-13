<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyJourney;
use App\Services\Press\TemplateLibrary;
use App\Services\Press\TemplateUses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The built-in presentation templates, read only. A deck is created from one with POST /api/decks {template: key}.
 */
class TemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'category' => ['nullable', 'string', Rule::in(array_keys(TemplateLibrary::CATEGORIES))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $all = TemplateLibrary::all();
        $needle = Str::lower(trim((string) ($v['q'] ?? '')));

        $data = array_values(array_filter($all, function (array $t) use ($v, $needle): bool {
            if (isset($v['category']) && $t['category'] !== $v['category']) {
                return false;
            }
            if ($needle === '') {
                return true;
            }
            $haystack = Str::lower($t['name'].' '.$t['blurb'].' '.$t['narrative'].' '.$t['category_name'].' '.implode(' ', $t['tags']));

            return str_contains($haystack, $needle);
        }));

        $categories = [];
        foreach (TemplateLibrary::CATEGORIES as $id => $name) {
            $categories[] = ['id' => $id, 'name' => $name, 'count' => count(array_filter($all, fn (array $t): bool => $t['category'] === $id))];
        }

        $user = $request->user();

        return response()->json(['data' => $data, 'categories' => $categories,
            'recent' => $user ? app(TemplateUses::class)->recent($user->id, $user->current_team_id) : [],
            'for_you' => $user ? $this->forYou($user) : null]);
    }

    /**
     * "For your business": the decks for the company's InfoDot journey stage, and why. Null when the stage is not known
     * (Connect off, a personal team, an account or company not linked, InfoDot out of reach).
     *
     * @return array{company: string, stage: string, stage_name: string, level: int|null, level_name: string|null, about: string, templates: list<string>}|null
     */
    private function forYou(User $user): ?array
    {
        $team = $user->currentTeam;
        if (! $team instanceof Team) {
            return null;
        }
        $journey = app(CompanyJourney::class)->for($user, $team);
        if ($journey === null) {
            return null;
        }
        $templates = TemplateLibrary::forStage($journey['stage']);

        return $templates === [] ? null : $journey + [
            'company' => (string) $team->name,
            'about' => CompanyJourney::STAGES[$journey['stage']],
            'templates' => $templates,
        ];
    }

    /**
     * Every slide of a built-in template, for the preview in the New sheet (T5): what "Use this template" makes, before
     * anything is made. Kept apart from show(), which every tile calls for its first slide.
     */
    public function slides(string $key): JsonResponse
    {
        $meta = TemplateLibrary::find($key);
        abort_if($meta === null, 404);

        $built = TemplateLibrary::build($key);

        return response()->json([
            'key' => $meta['key'],
            'w' => 1920,
            'h' => 1080,
            'theme_data' => $built['theme'],
            'sections' => $built['sections'],
            'slides' => $built['slides'],
        ]);
    }

    public function show(string $key): JsonResponse
    {
        $meta = TemplateLibrary::find($key);
        abort_if($meta === null, 404);

        $built = TemplateLibrary::build($key);

        return response()->json([
            'template' => $meta + [
                'theme_data' => $built['theme'],
                'sections' => $built['sections'],
                'outline' => array_map(fn (array $s): array => ['title' => $s['title'], 'layout' => $s['layout'], 'section_id' => $s['section_id']], $built['slides']),
                'preview' => ['w' => 1920, 'h' => 1080, 'slide' => $built['slides'][0]],
            ],
        ]);
    }
}
