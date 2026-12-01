<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * EA-2 (D-03): "Download my data" on the profile page. A JSON file of the signed-in person's own rows: profile,
 * team memberships (team names they already see), the titles of decks they own, their comments, the reviews they
 * asked for or were asked to give, their export history and their AI usage records. Nothing about other people
 * beyond the deck and team names already shown to this person: no other person's name, e-mail or comments.
 * Secrets (password hash, two-factor secret and recovery codes, tokens) are never included.
 */
class PersonalDataExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $id = (int) $user->id;

        $deckTitles = fn (array $deckIds) => $deckIds === [] ? collect() : DB::table('decks')->whereIn('id', array_unique($deckIds))->pluck('title', 'id');

        $comments = DB::table('deck_comments')->where('user_id', $id)->orderBy('id')
            ->get(['id', 'deck_id', 'slide_id', 'parent_id', 'body', 'resolved_at', 'created_at', 'updated_at']);
        $reviews = DB::table('deck_reviews')->where(fn ($q) => $q->where('requested_by', $id)->orWhere('reviewer_id', $id))->orderBy('id')
            ->get(['id', 'deck_id', 'requested_by', 'reviewer_id', 'status', 'round', 'note', 'decision_note', 'decided_at', 'created_at']);
        $titles = $deckTitles([...$comments->pluck('deck_id')->all(), ...$reviews->pluck('deck_id')->all()]);

        $data = [
            'format' => 'dot-press/personal-data/v1',
            'generated_at' => now()->toIso8601String(),
            'note' => 'Your own records in Dot.Press. Deck content is downloaded from each deck (Export). To correct or delete anything, write to privacy@infodot.co.za.',
            'profile' => [
                'id' => $id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => optional($user->email_verified_at)->toIso8601String(),
                'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
                'created_at' => optional($user->created_at)->toIso8601String(),
                'updated_at' => optional($user->updated_at)->toIso8601String(),
            ],
            'teams' => $user->allTeams()->map(fn ($team) => [
                'id' => $team->id,
                'name' => $team->name,
                'role' => (int) $team->user_id === $id ? 'owner' : ($team->membership->role ?? null),
                'personal_team' => (bool) $team->personal_team,
            ])->values()->all(),
            'decks_owned' => DB::table('decks')->where('user_id', $id)->orderBy('id')->get(['id', 'title', 'status', 'visibility', 'created_at', 'updated_at'])->all(),
            'comments' => $comments->map(fn ($c) => [...(array) $c, 'deck_title' => $titles[$c->deck_id] ?? null])->all(),
            'reviews' => $reviews->map(fn ($r) => [
                'id' => $r->id,
                'deck_id' => $r->deck_id,
                'deck_title' => $titles[$r->deck_id] ?? null,
                'your_role' => (int) $r->requested_by === $id ? ((int) $r->reviewer_id === $id ? 'requester and reviewer' : 'requester') : 'reviewer',
                'status' => $r->status,
                'round' => $r->round,
                'note' => $r->note,
                'decision_note' => $r->decision_note,
                'decided_at' => $r->decided_at,
                'created_at' => $r->created_at,
            ])->all(),
            'exports' => DB::table('deck_exports')->where('user_id', $id)->orderBy('id')->get(['id', 'deck_id', 'format', 'status', 'created_at', 'expires_at'])->all(),
            'ai_usage' => DB::table('ai_usage_logs')->where('user_id', $id)->orderBy('id')
                ->get(['id', 'deck_id', 'action', 'provider', 'model', 'status', 'safety_blocked', 'safety_reason', 'input_tokens', 'output_tokens', 'prompt', 'response', 'created_at'])->all(),
        ];

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="dot-press-my-data-'.now()->format('Y-m-d').'.json"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
