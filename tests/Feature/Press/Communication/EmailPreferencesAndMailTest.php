<?php

namespace Tests\Feature\Press\Communication;

use App\Models\DeckReview;
use App\Models\User;
use App\Notifications\DeckMention;
use App\Notifications\DeckShared;
use App\Notifications\QueuedResetPassword;
use App\Notifications\ReviewDecided;
use App\Notifications\ReviewRequested;
use App\Services\Press\Comments;
use App\Services\Press\DeckLinks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Press\AccessTestCase;

/** EA-4 E-03 (preferences), E-05 (no mail inside a request), E-06 (mention cap), E-07 (direct links, branding). */
class EmailPreferencesAndMailTest extends AccessTestCase
{
    // ---- E-03 preferences ----------------------------------------------------------------------------------------

    public function test_preferences_default_on_and_are_saved_from_the_profile(): void
    {
        $fresh = $this->viewer->fresh();
        $this->assertTrue($fresh->email_mentions);
        $this->assertTrue($fresh->email_reviews);
        $this->assertTrue($fresh->email_shares);

        $this->actingAs($this->viewer)->put('/user/email-preferences', ['mentions' => false, 'reviews' => true, 'shares' => false])
            ->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $this->viewer->fresh();
        $this->assertFalse($fresh->email_mentions);
        $this->assertTrue($fresh->email_reviews);
        $this->assertFalse($fresh->email_shares);
        $this->assertFalse($fresh->wantsEmail('mentions'));
        $this->assertTrue($fresh->wantsEmail('account'), 'account mail is not optional');
    }

    public function test_preferences_need_every_category_as_a_boolean_and_a_signed_in_user(): void
    {
        $this->actingAs($this->viewer)->put('/user/email-preferences', ['mentions' => 'perhaps'])
            ->assertSessionHasErrorsIn('emailPreferences', ['mentions', 'reviews', 'shares']);
        $this->assertTrue($this->viewer->fresh()->email_mentions);
    }

    public function test_a_guest_cannot_change_preferences(): void
    {
        $this->put('/user/email-preferences', ['mentions' => false, 'reviews' => false, 'shares' => false])->assertRedirect('/login');
    }

    public function test_the_profile_page_receives_the_preferences(): void
    {
        $this->actingAs($this->viewer)->get('/user/profile')->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.user.email_mentions', true)->where('auth.user.email_shares', true));
    }

    public function test_via_respects_the_preferences_and_keeps_the_notification_centre(): void
    {
        $this->viewer->forceFill(['email_mentions' => false, 'email_reviews' => false, 'email_shares' => false])->save();
        $person = $this->viewer->fresh();
        $comment = $this->deck->comments()->create(['user_id' => $this->editor->id, 'body' => 'hi']);
        $review = DeckReview::create(['deck_id' => $this->deck->id, 'requested_by' => $this->editor->id, 'reviewer_id' => $person->id, 'status' => 'pending', 'round' => 1]);

        $this->assertSame(['database'], (new DeckMention($this->deck, $comment, $this->editor))->via($person));
        $this->assertSame(['database'], (new ReviewRequested($this->deck, $review, $this->editor))->via($person));
        $this->assertSame(['database'], (new ReviewDecided($this->deck, $review, $this->editor))->via($person));
        $this->assertSame(['database'], (new DeckShared($this->deck, $this->editor, 'viewer'))->via($person));

        $this->assertSame(['mail', 'database'], (new DeckShared($this->deck, $this->editor, 'viewer'))->via($this->admin->fresh()));
    }

    public function test_sharing_a_deck_notifies_the_person_once(): void
    {
        Notification::fake();
        $person = User::factory()->withPersonalTeam()->create(['name' => 'New Person']);

        $this->actingAs($this->owner)->postJson("/api/decks/{$this->deck->id}/sharing/people", ['email' => $person->email, 'role' => 'commenter'])->assertCreated();
        $this->actingAs($this->owner)->patchJson("/api/decks/{$this->deck->id}/sharing/people/{$person->id}", ['role' => 'editor'])->assertOk();

        Notification::assertSentToTimes($person, DeckShared::class, 1);
        $this->assertInstanceOf(ShouldQueue::class, new DeckShared($this->deck, $this->owner, 'viewer'));
    }

    // ---- E-06 mention cap ----------------------------------------------------------------------------------------

    public function test_mention_mail_is_capped_per_recipient_per_deck_but_every_mention_reaches_the_centre(): void
    {
        config(['press.mention_mails_per_deck_per_hour' => 2]);
        RateLimiter::clear(Comments::mentionMailKey($this->deck, $this->viewer));
        Notification::fake();

        for ($i = 0; $i < 4; $i++) {
            $this->actingAs($this->editor)->postJson("/api/decks/{$this->deck->id}/comments", ['body' => "ping {$i} @[v]({$this->viewer->id})"])->assertCreated();
        }

        Notification::assertSentToTimes($this->viewer, DeckMention::class, 4);
        $mailed = 0;
        Notification::assertSentTo($this->viewer, DeckMention::class, function (DeckMention $n, array $channels) use (&$mailed) {
            $this->assertContains('database', $channels);
            $mailed += in_array('mail', $channels, true) ? 1 : 0;

            return true;
        });
        $this->assertSame(2, $mailed);
    }

    public function test_mention_cap_is_per_deck(): void
    {
        config(['press.mention_mails_per_deck_per_hour' => 1]);
        $other = $this->makeDeck('team', 'Other deck');
        RateLimiter::clear(Comments::mentionMailKey($this->deck, $this->viewer));
        RateLimiter::clear(Comments::mentionMailKey($other, $this->viewer));
        Notification::fake();

        $this->actingAs($this->editor)->postJson("/api/decks/{$this->deck->id}/comments", ['body' => "a @[v]({$this->viewer->id})"])->assertCreated();
        $this->actingAs($this->editor)->postJson("/api/decks/{$other->id}/comments", ['body' => "b @[v]({$this->viewer->id})"])->assertCreated();

        $mailed = 0;
        Notification::assertSentTo($this->viewer, DeckMention::class, function (DeckMention $n, array $channels) use (&$mailed) {
            $mailed += in_array('mail', $channels, true) ? 1 : 0;

            return true;
        });
        $this->assertSame(2, $mailed);
    }

    // ---- E-05 nothing sent inside a request --------------------------------------------------------------------

    public function test_reset_and_notification_mail_is_queued(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new QueuedResetPassword('token'));
        foreach ([DeckMention::class, ReviewRequested::class, ReviewDecided::class, DeckShared::class] as $class) {
            $this->assertTrue(is_subclass_of($class, ShouldQueue::class), $class.' is sent inside the request');
        }
    }

    public function test_a_failing_mail_transport_never_fails_the_request(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

        $this->actingAs($this->editor)->postJson("/api/decks/{$this->deck->id}/comments", ['body' => "x @[v]({$this->viewer->id})"])->assertCreated();
        $this->actingAs($this->owner)->post('/teams/'.$this->team->id.'/members', ['email' => 'new-member@example.test', 'role' => 'editor'])
            ->assertSessionHasNoErrors();

        $this->assertGreaterThan(0, DB::table('jobs')->count());
    }

    // ---- E-07 links and branding ---------------------------------------------------------------------------------

    public function test_mail_links_go_straight_to_the_editor(): void
    {
        $this->assertSame(route('press.editor', ['deck' => $this->deck->id, 'slide' => $this->slide->id]), DeckLinks::editor($this->deck, $this->slide->id));
        $this->assertSame(route('press.editor', ['deck' => $this->deck->id]), DeckLinks::editor($this->deck));
        $this->assertSame(route('press.editor', ['deck' => $this->deck->id]), DeckLinks::editor($this->deck, 999999), 'a slide of another deck is dropped');
        $this->assertStringNotContainsString('/editor/', DeckLinks::editor($this->deck, $this->slide->id));

        $this->actingAs($this->viewer)->get(DeckLinks::editorPath($this->deck, $this->slide->id))->assertOk();
    }

    public function test_mail_branding_comes_from_config_not_app_name(): void
    {
        config(['app.name' => 'Laravel']);
        $comment = $this->deck->comments()->create(['user_id' => $this->editor->id, 'body' => 'hello', 'slide_id' => $this->slide->id]);
        $mail = (new DeckMention($this->deck, $comment, $this->editor))->toMail($this->viewer);

        $html = (string) $mail->render();
        $this->assertStringNotContainsString('Laravel', $html);
        $this->assertStringContainsString('Dot.Press', $html);
        $this->assertStringContainsString('#email-preferences', $html);
        $this->assertStringContainsString('/decks/'.$this->deck->id.'?slide='.$this->slide->id, $mail->actionUrl);

        $reset = (string) (new QueuedResetPassword('token'))->toMail($this->viewer)->render();
        $this->assertStringNotContainsString('Laravel', $reset);
        $this->assertStringNotContainsString('#email-preferences', $reset, 'account mail cannot be switched off');
    }
}
