<?php

namespace Tests\Feature\Press\Communication;

use App\Models\DeckComment;
use App\Notifications\DeckMention;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Press\AccessTestCase;

/**
 * R3-09: a mention opens the comment, not only the slide. The mail and the notification centre link carry the thread
 * (`&comment=`), and the editor page receives it as `startComment` so it opens the comments panel on that thread.
 */
class MentionDeepLinkTest extends AccessTestCase
{
    public function test_the_mail_and_the_centre_link_name_the_comment_thread(): void
    {
        $this->actingAs($this->editor)->postJson("/api/decks/{$this->deck->id}/comments", [
            'body' => "Look @[v]({$this->viewer->id})", 'slide_id' => $this->slide->id,
        ])->assertCreated();
        $comment = DeckComment::where('deck_id', $this->deck->id)->latest('id')->firstOrFail();

        $mail = (new DeckMention($this->deck, $comment, $this->editor))->toMail($this->viewer);
        $this->assertStringContainsString("/decks/{$this->deck->id}?slide={$this->slide->id}&comment={$comment->id}", (string) $mail->actionUrl);

        $item = $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk()->json('data.0');
        $this->assertSame("/decks/{$this->deck->id}?slide={$this->slide->id}&comment={$comment->id}", $item['url']);
    }

    public function test_a_mention_in_a_reply_opens_the_thread_it_belongs_to(): void
    {
        $root = DeckComment::create(['deck_id' => $this->deck->id, 'user_id' => $this->owner->id, 'body' => 'Root', 'mentions' => []]);
        $reply = DeckComment::create(['deck_id' => $this->deck->id, 'user_id' => $this->editor->id, 'parent_id' => $root->id, 'body' => 'Reply', 'mentions' => []]);

        $mail = (new DeckMention($this->deck, $reply, $this->editor))->toMail($this->viewer);
        $this->assertStringContainsString("comment={$root->id}", (string) $mail->actionUrl);
        $this->assertSame($root->id, (new DeckMention($this->deck, $reply, $this->editor))->toArray($this->viewer)['thread_id']);
    }

    public function test_the_editor_receives_the_comment_to_open(): void
    {
        $this->actingAs($this->viewer)->get("/decks/{$this->deck->id}?comment=42")
            ->assertInertia(fn (Assert $page) => $page->component('Press/Editor')->where('startComment', 42));
        $this->actingAs($this->viewer)->get("/decks/{$this->deck->id}?comment=x")
            ->assertInertia(fn (Assert $page) => $page->where('startComment', null));
    }
}
