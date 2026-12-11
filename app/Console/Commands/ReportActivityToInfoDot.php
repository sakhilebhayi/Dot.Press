<?php

namespace App\Console\Commands;

use App\Models\Deck;
use App\Models\DeckComment;
use App\Models\DeckReview;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what in its Dot.Press decks waits for someone, and the figures for
 * its Dot.Press card. A company's decks are those of its projects (projects carry the team), templates and archived decks left out.
 *
 *   reviews still pending go to the person named as reviewer (only they can decide, DeckReviewController::decide),
 *   open comment threads go to the deck's owner, as one item per deck with the count.
 *
 * An item goes to its person when they signed in through InfoDot; otherwise to the company's owners and admins. No comment text and no
 * review note is sent. Each report is the company's whole current set ("complete"), so anything decided or resolved drops out on the
 * next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'press:report-activity';

    protected $description = 'Send each linked company\'s pending deck reviews and open comments to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Press on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Press card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $reviews = DeckReview::query()->where('status', 'pending')->whereIn('deck_id', $this->decks($team)->select('id'))->count();
        $inReview = $this->decks($team)->where('status', 'in_review')->count();
        $comments = $this->openComments($team)->count();
        $approved = $this->decks($team)->where('status', 'approved')->count();

        return [
            ['label' => 'Reviews waiting', 'count' => $reviews, 'tone' => $reviews > 0 ? 'attention' : 'normal', 'url' => route('dashboard')],
            ['label' => 'Open comments', 'count' => $comments, 'tone' => $comments > 0 ? 'warning' : 'normal', 'url' => route('dashboard')],
            ['label' => 'Decks in review', 'count' => $inReview, 'tone' => 'normal', 'url' => route('dashboard')],
            ['label' => 'Approved decks', 'count' => $approved, 'tone' => 'good', 'url' => route('dashboard')],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $reviews = DeckReview::query()->where('status', 'pending')->whereIn('deck_id', $this->decks($team)->select('id'))
            ->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $threads = $this->openComments($team)->groupBy('deck_id')->selectRaw('deck_id, count(*) as open_count, min(created_at) as oldest')
            ->orderBy('deck_id')->limit(self::LIMIT)->get();

        $decks = Deck::query()->withoutGlobalScopes()->whereIn('id', $reviews->pluck('deck_id')->merge($threads->pluck('deck_id'))->unique())->get()->keyBy('id');
        $people = $this->people($reviews->pluck('reviewer_id')->merge($decks->pluck('user_id')));

        $items = $reviews->map(function (DeckReview $review) use ($decks, $people) {
            $asked = CarbonImmutable::instance($review->created_at ?? now());

            return $this->item('review-'.$review->id, 'Review the deck: '.($decks->get($review->deck_id)->title ?? 'a deck'),
                'Asked on '.$asked->format('j M'), 'approval', 'high', $review->deck_id, $asked, $people->get($review->reviewer_id));
        });

        $items = $items->concat($threads->map(function (DeckComment $thread) use ($decks, $people) {
            $deck = $decks->get($thread->deck_id);
            $count = (int) $thread->getAttribute('open_count');
            $oldest = CarbonImmutable::parse((string) $thread->getAttribute('oldest'));

            return $this->item('comments-'.$thread->deck_id, $count.' open '.($count === 1 ? 'comment' : 'comments').': '.($deck->title ?? 'a deck'),
                'Oldest from '.$oldest->format('j M'), 'reply', 'normal', $thread->deck_id, $oldest, $deck !== null ? $people->get($deck->user_id) : null);
        }));

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->values()->all();
    }

    /**
     * The company's live decks. Deck and Project carry an access scope that only applies to a signed-in person, so the team is named here.
     *
     * @return Builder<Deck>
     */
    private function decks(Team $team): Builder
    {
        $projects = Project::query()->withoutGlobalScopes()->where('team_id', $team->id)->select('id');

        return Deck::query()->withoutGlobalScopes()->whereIn('project_id', $projects)->where('is_template', false)->whereNull('archived_at');
    }

    /**
     * Unresolved comment threads (top-level comments) on the company's live decks.
     *
     * @return Builder<DeckComment>
     */
    private function openComments(Team $team): Builder
    {
        return DeckComment::query()->whereIn('deck_id', $this->decks($team)->select('id'))->whereNull('parent_id')->whereNull('resolved_at');
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return Collection<int, string>
     */
    private function people(Collection $ids): Collection
    {
        return User::query()->whereIn('id', $ids->filter()->unique())->whereNotNull('infodot_user_uuid')->pluck('infodot_user_uuid', 'id');
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, int $deckId, CarbonImmutable $at, ?string $person): array
    {
        return array_filter([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => route('press.editor', $deckId),
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ], fn ($value) => $value !== null);
    }
}
