<?php

namespace Tests\Feature\Press;

use App\Models\DeckComment;
use App\Models\Project;
use App\Models\User;
use App\Services\Press\Reviews;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what waits in its Dot.Press decks (pending reviews, for
 * the named reviewer; open comment threads, for the deck's owner) with its card figures. No comment text or review note is sent.
 */
class ReportActivityToInfoDotTest extends AccessTestCase
{
    private const HUB = 'https://hub.test';

    private const COMPANY = '22222222-2222-4222-8222-222222222222';

    private const REVIEWER = '11111111-1111-4111-8111-111111111111';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->team->forceFill(['personal_team' => false, 'infodot_team_uuid' => self::COMPANY])->save();
        $this->reviewer = $this->member('editor', 'Reviewer A');
        $this->reviewer->forceFill(['infodot_user_uuid' => self::REVIEWER])->save();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'press', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function comment(int $deckId, ?int $parent = null, bool $resolved = false): DeckComment
    {
        return DeckComment::create(['deck_id' => $deckId, 'user_id' => $this->viewer->id, 'body' => 'Fix the secret figure on slide two', 'parent_id' => $parent,
            'resolved_at' => $resolved ? now() : null, 'resolved_by' => $resolved ? $this->owner->id : null]);
    }

    public function test_pending_reviews_go_to_the_reviewer_and_open_comments_to_the_decks_owner(): void
    {
        Carbon::setTestNow('2026-12-07 09:00');
        $review = app(Reviews::class)->request($this->deck, $this->editor, [$this->reviewer->id], 'Check the secret plan')[0];
        $open = $this->comment($this->deck->id);
        $this->comment($this->deck->id, $open->id);
        $this->comment($this->deck->id);
        $this->comment($this->deck->id, null, true);
        $quiet = $this->makeDeck('team', 'Quiet deck');
        $this->comment($quiet->id, null, true);

        // A template and another company's deck never reach the report.
        $template = $this->makeDeck('team', 'Template');
        $template->forceFill(['is_template' => true])->save();
        $this->comment($template->id);
        $theirs = Project::create(['user_id' => $this->outsider->id, 'team_id' => $this->otherTeam->id, 'name' => 'Theirs', 'slug' => 'theirs-'.uniqid()]);
        $other = $this->makeDeck('team', 'Their deck');
        $other->forceFill(['project_id' => $theirs->id])->save();
        $this->comment($other->id);

        Carbon::setTestNow('2026-12-08 10:00');
        $this->artisan('press:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $this->assertSame(['review-'.$review->id, 'comments-'.$this->deck->id], array_column($report['items'], 'id'));

        [$ask, $thread] = $report['items'];
        $this->assertSame(['Review the deck: '.$this->deck->title, 'approval', 'high', 'person', self::REVIEWER],
            [$ask['title'], $ask['kind'], $ask['priority'], $ask['audience'], $ask['person']]);
        $this->assertSame(route('press.editor', $this->deck->id), $ask['url']);
        $this->assertSame(['2 open comments: '.$this->deck->title, 'reply', 'approvers'], [$thread['title'], $thread['kind'], $thread['audience']],
            'Two open threads (a reply is not a thread); the owner has no InfoDot sign-in, so it goes to the approvers');
        $this->assertStringNotContainsString('secret', json_encode($report), 'No comment text or review note is sent');

        $this->assertSame(['Reviews waiting' => 1, 'Open comments' => 2, 'Decks in review' => 1, 'Approved decks' => 0],
            collect($report['summary'])->pluck('count', 'label')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('press:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('press:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'press:report-activity'));
        $this->assertNotNull($event, 'press:report-activity is scheduled');
        $this->assertSame('31 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
