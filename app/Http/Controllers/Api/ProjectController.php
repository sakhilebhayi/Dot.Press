<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * No explicit team filter needed: Project's HasTeamScope trait
     * already restricts every query to teams the authenticated user
     * belongs to, so this lists every project the user's teams own
     * (not just projects they personally created).
     *
     * The access scope also admits another team's project when one of its decks was shared with the person. They see
     * only its id and name (see outsideView), never the team's description or settings.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Project::class);

        $teamIds = $request->user()->allTeams()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return Project::query()
            ->latest('id')
            ->paginate(15)
            ->through(fn (Project $project) => in_array((int) $project->team_id, $teamIds, true) ? $project : self::outsideView($project));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Project::class);

        $payload = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'settings' => ['nullable', 'array'],
        ]);

        $project = $request->user()->projects()->create([
            ...$payload,
            'team_id' => $request->user()->currentTeam->id,
        ]);

        return response()->json($project, 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Project $project)
    {
        $this->authorize('view', $project);

        $project->load('decks');

        if (! $request->user()->allTeams()->contains('id', $project->team_id)) {
            return self::outsideView($project) + ['decks' => $project->decks];
        }

        return $project;
    }

    /**
     * What a person outside the project's team sees of it (they were given a deck in it): its id and name, nothing of
     * the team's description, settings or ids.
     *
     * @return array{id: int, name: string}
     */
    private static function outsideView(Project $project): array
    {
        return ['id' => (int) $project->id, 'name' => (string) $project->name];
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $payload = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'settings' => ['sometimes', 'nullable', 'array'],
        ]);

        $project->update($payload);

        return $project->fresh();
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Project $project)
    {
        $this->authorize('delete', $project);

        // One request must not erase a team's whole library: archive or delete the decks first, on purpose.
        if ($project->decks()->withoutGlobalScopes()->exists()) {
            return response()->json(['message' => 'This project still holds decks. Delete or archive them first.'], 409);
        }

        $project->delete();

        return response()->noContent();
    }
}
