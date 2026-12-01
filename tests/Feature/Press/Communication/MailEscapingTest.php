<?php

namespace Tests\Feature\Press\Communication;

use App\Models\DeckComment;
use App\Models\DeckReview;
use App\Models\User;
use App\Notifications\DeckMention;
use App\Notifications\DeckShared;
use App\Notifications\ReviewDecided;
use App\Services\Press\MailText;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Laravel\Jetstream\Mail\TeamInvitation;
use Tests\Feature\Press\AccessTestCase;

/**
 * R3-02: text a member typed reaches the HTML part escaped exactly once (no `&amp;amp;`) and the text part as typed (no
 * backslashes), while Markdown in it still never becomes a link, picture or emphasis.
 */
class MailEscapingTest extends AccessTestCase
{
    private const NAME = 'O\'Brien & Sons "R&D" <x>';

    /** @return array{0: string, 1: string} the HTML and text parts */
    private function parts(MailMessage $mail): array
    {
        $html = (string) $mail->render();
        $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

        return [$html, $text];
    }

    private function assertOnceEscaped(string $html, string $needle): void
    {
        // CommonMark escapes & < > once; the CSS inliner writes quotes in text as plain characters.
        $this->assertStringContainsString(htmlspecialchars($needle, ENT_NOQUOTES), $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('&amp;quot;', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('&amp;#', $html);
    }

    public function test_a_share_mail_shows_names_and_titles_correctly_in_both_parts(): void
    {
        $sharer = User::factory()->create(['name' => self::NAME]);
        $this->deck->forceFill(['title' => 'R&D plan: "Q4" <draft>'])->save();

        [$html, $text] = $this->parts((new DeckShared($this->deck->fresh(), $sharer, 'editor'))->toMail($this->owner));

        $this->assertOnceEscaped($html, self::NAME);
        $this->assertOnceEscaped($html, 'R&D plan: "Q4" <draft>');
        $this->assertStringNotContainsString('<x>', $html);
        $this->assertStringContainsString(self::NAME.' added you to "R&D plan: "Q4" <draft>" as an editor.', $text);
        $this->assertStringContainsString('Dot.Press', $text);
        $this->assertStringNotContainsString('\\', $text);
    }

    public function test_a_mention_and_a_review_note_keep_quotes_and_ampersands_and_stay_inert(): void
    {
        $author = User::factory()->create(['name' => self::NAME]);
        $body = 'Use "R&D" figures, *not* [click](https://evil.example) ![t](https://evil.example/t.gif)';
        $comment = DeckComment::create(['deck_id' => $this->deck->id, 'user_id' => $author->id, 'body' => $body, 'mentions' => []]);

        [$html, $text] = $this->parts((new DeckMention($this->deck, $comment, $author))->toMail($this->owner));

        $this->assertOnceEscaped($html, self::NAME);
        $this->assertStringContainsString('Use "R&amp;D" figures, *not* [click](https://evil.example)', $html);
        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('src="https://evil.example', $html);
        $this->assertStringNotContainsString('<em>not</em>', $html);
        $this->assertStringContainsString($body, $text);
        $this->assertStringNotContainsString('\\', $text);

        $review = DeckReview::create(['deck_id' => $this->deck->id, 'requested_by' => $this->owner->id, 'reviewer_id' => $author->id, 'status' => 'approved', 'round' => 1, 'decision_note' => $body]);
        [$html, $text] = $this->parts((new ReviewDecided($this->deck, $review, $author))->toMail($this->owner));
        $this->assertOnceEscaped($html, self::NAME);
        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringContainsString('"'.$body.'"', $text);
        $this->assertStringNotContainsString('\\', $text);
    }

    public function test_the_team_invitation_names_the_team_correctly_in_both_parts(): void
    {
        $this->team->forceFill(['name' => self::NAME])->save();
        $invitation = $this->team->teamInvitations()->create(['email' => 'invitee@example.test', 'role' => 'editor']);

        $mail = new TeamInvitation($invitation);
        $html = (string) $mail->render();

        $this->assertOnceEscaped($html, self::NAME);
        $mail->assertSeeInText('You have been invited to join '.self::NAME.' on Dot.Press.', false);
        $mail->assertDontSeeInText('\\', false);
    }

    public function test_a_markdown_link_in_a_name_is_still_not_a_link(): void
    {
        $sharer = User::factory()->create(['name' => '[click](https://evil.example)']);
        [$html, $text] = $this->parts((new DeckShared($this->deck, $sharer, 'viewer'))->toMail($this->owner));

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringContainsString('[click](https://evil.example) added you', $html);
        $this->assertStringContainsString('[click](https://evil.example) added you', $text);
    }

    public function test_plain_turns_every_markdown_and_html_character_into_a_reference(): void
    {
        $this->assertSame('a&#91;b&#93;&#40;c&#41; &#38; &#60;d&#62;', MailText::plain('a[b](c) & <d>'));
        $this->assertSame('one line', MailText::plain("one\r\nline"));
    }
}
