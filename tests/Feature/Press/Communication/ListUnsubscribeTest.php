<?php

namespace Tests\Feature\Press\Communication;

use App\Models\DeckComment;
use App\Models\DeckReview;
use App\Models\User;
use App\Notifications\DeckMention;
use App\Notifications\DeckShared;
use App\Notifications\QueuedResetPassword;
use App\Notifications\ReviewRequested;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Laravel\Jetstream\Mail\TeamInvitation;
use Symfony\Component\Mime\Email;
use Tests\Feature\Press\AccessTestCase;

/**
 * R3-11: optional mail (mentions, reviews, shares) carries List-Unsubscribe and List-Unsubscribe-Post (RFC 8058) with a
 * URL signed for that person and category; account and security mail never does. The one-click POST switches only that
 * category off; following the link in a browser goes to the profile's email preferences.
 */
class ListUnsubscribeTest extends AccessTestCase
{
    /** @var list<Email> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageSent::class, function (MessageSent $e): void {
            $message = $e->message;
            if ($message instanceof Email) {
                $this->sent[] = $message;
            }
        });
    }

    private function last(): Email
    {
        $this->assertNotEmpty($this->sent, 'a mail was sent');

        return end($this->sent);
    }

    public function test_optional_mails_carry_the_one_click_headers_for_their_category(): void
    {
        $comment = DeckComment::create(['deck_id' => $this->deck->id, 'user_id' => $this->editor->id, 'body' => 'hi', 'mentions' => []]);
        $review = DeckReview::create(['deck_id' => $this->deck->id, 'requested_by' => $this->editor->id, 'reviewer_id' => $this->viewer->id, 'status' => 'pending', 'round' => 1]);

        foreach ([
            'mentions' => new DeckMention($this->deck, $comment, $this->editor),
            'reviews' => new ReviewRequested($this->deck, $review, $this->editor),
            'shares' => new DeckShared($this->deck, $this->editor, 'viewer'),
        ] as $category => $notification) {
            $this->viewer->notify($notification);
            $headers = $this->last()->getHeaders();
            $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString(), $category);
            $value = (string) $headers->get('List-Unsubscribe')?->getBodyAsString();
            $this->assertMatchesRegularExpression('#^<https?://[^>]+/email/unsubscribe/'.$this->viewer->id.'/'.$category.'\?signature=[0-9a-f]+>$#', $value, $category);
        }
    }

    public function test_account_and_security_mail_never_carries_them(): void
    {
        $this->viewer->notify(new QueuedResetPassword('token'));
        $this->assertNull($this->last()->getHeaders()->get('List-Unsubscribe'));
        $this->assertNull($this->last()->getHeaders()->get('List-Unsubscribe-Post'));

        $invitation = $this->team->teamInvitations()->create(['email' => 'invitee@example.test', 'role' => 'editor']);
        Mail::to('invitee@example.test')->send(new TeamInvitation($invitation));
        $this->assertNull($this->last()->getHeaders()->get('List-Unsubscribe'));
    }

    public function test_the_signed_one_click_post_switches_off_only_that_category(): void
    {
        $url = URL::signedRoute('press.email.unsubscribe', ['user' => $this->viewer->id, 'category' => 'mentions']);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $fresh = User::findOrFail($this->viewer->id);
        $this->assertFalse($fresh->wantsEmail('mentions'));
        $this->assertTrue($fresh->wantsEmail('reviews'));
        $this->assertTrue($fresh->wantsEmail('shares'));
    }

    public function test_an_unsigned_or_altered_link_changes_nothing(): void
    {
        $url = URL::signedRoute('press.email.unsubscribe', ['user' => $this->viewer->id, 'category' => 'mentions']);

        $this->post(str_replace('/'.$this->viewer->id.'/', '/'.$this->owner->id.'/', $url))->assertForbidden();
        $this->post('/email/unsubscribe/'.$this->viewer->id.'/mentions')->assertForbidden();
        $this->post(URL::signedRoute('press.email.unsubscribe', ['user' => $this->viewer->id, 'category' => 'security']))->assertNotFound();
        $this->assertTrue(User::findOrFail($this->viewer->id)->wantsEmail('mentions'));
        $this->assertTrue(User::findOrFail($this->owner->id)->wantsEmail('mentions'));
    }

    public function test_following_the_link_in_a_browser_goes_to_the_email_preferences_and_changes_nothing(): void
    {
        $url = URL::signedRoute('press.email.unsubscribe', ['user' => $this->viewer->id, 'category' => 'mentions']);

        $this->get($url)->assertRedirect(route('profile.show').'#email-preferences');
        $this->assertTrue(User::findOrFail($this->viewer->id)->wantsEmail('mentions'));
    }
}
