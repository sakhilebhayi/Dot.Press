<?php

namespace Tests\Feature\Press\Security;

use App\Models\DeckComment;
use App\Services\Press\Comments;
use App\Services\Press\Privacy\FormerMember;
use App\Services\Press\Reviews;
use App\Services\Press\Sharing;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\Feature\Press\AccessTestCase;

/**
 * EA-8 R1-05: after an account is deleted, the records that stay with other people (deck activity, their
 * notifications, their comments) no longer name the person, and the person's own notifications are gone.
 */
class FormerMemberTest extends AccessTestCase
{
    private const NAME = 'Thandi Nkosi';

    public function test_a_deleted_person_is_no_longer_named_in_other_peoples_records(): void
    {
        $person = $this->member('editor', self::NAME);
        $private = $this->makeDeck('private', 'Board only', $this->editor);

        Sharing::addPerson($private, $this->editor, $person, 'editor');            // activity: "shared with Thandi"
        Sharing::removePerson($private, $this->editor, $person);                    // activity: "removed Thandi"
        Sharing::addPerson($this->deck, $this->editor, $this->outsiderShare(), 'viewer');
        Reviews::request($this->deck, $this->editor, [$person->id], 'Please look');  // activity: review requested of Thandi
        Comments::create($this->deck, $person, 'Thoughts @['.$this->editor->name.']('.$this->editor->id.') secret words');
        $mention = Comments::create($this->deck, $this->editor, 'Over to @['.self::NAME.']('.$person->id.')');
        Sharing::addPerson($private, $this->editor, $person, 'viewer');              // Thandi's own notification

        $this->assertGreaterThan(0, $this->mentions(self::NAME), 'the setup names the person');
        $this->assertGreaterThan(0, DB::table('notifications')->where('notifiable_id', $person->id)->where('data', 'like', '%deck.shared%')->count());

        app(DeletesUsers::class)->delete($person);

        $this->assertSame(0, $this->mentions(self::NAME), 'no record names the deleted person');
        $this->assertSame(0, $this->mentions('secret words'), 'mention notifications keep no excerpt of their deleted comment');
        $this->assertSame(0, DB::table('notifications')->where('notifiable_type', $person->getMorphClass())->where('notifiable_id', $person->id)->count());

        $byThem = DB::table('notifications')->where('notifiable_id', $this->editor->id)->get()
            ->map(fn ($n) => json_decode($n->data, true))->firstWhere('kind', 'deck.mention');
        $this->assertSame(['id' => $person->id, 'name' => FormerMember::NAME], $byThem['by']);
        $this->assertNull($byThem['excerpt'] ?? null);

        $shared = DB::table('deck_activity')->where('event', 'shared')->get()->map(fn ($a) => json_decode($a->meta, true))
            ->filter(fn ($m) => ($m['user_id'] ?? null) === $person->id);
        $this->assertCount(3, $shared);
        $this->assertSame([FormerMember::NAME], $shared->pluck('name')->unique()->values()->all());
        $this->assertSame('@['.FormerMember::NAME.']('.$person->id.')', substr(DeckComment::find($mention->id)->body, strlen('Over to ')));

        // other people keep their names
        $this->assertGreaterThan(0, $this->mentions('Sam Shared'));
        $this->assertGreaterThan(0, $this->mentions($this->editor->name));
    }

    public function test_a_failed_deletion_leaves_every_name_in_place(): void
    {
        $person = $this->member('editor', self::NAME);
        Sharing::addPerson($this->makeDeck('private', 'P', $this->editor), $this->editor, $person, 'viewer');

        try {
            DB::transaction(function () use ($person): void {
                FormerMember::scrub($person);
                throw new \RuntimeException('deletion failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertGreaterThan(0, $this->mentions(self::NAME));
    }

    private function outsiderShare()
    {
        return $this->sharedWith('viewer', $this->makeDeck('team', 'Other'), 'Sam Shared');
    }

    /** Rows in activity, notifications and comments whose stored text contains $text. */
    private function mentions(string $text): int
    {
        return DB::table('deck_activity')->where('meta', 'like', '%'.$text.'%')->count()
            + DB::table('notifications')->where('data', 'like', '%'.$text.'%')->count()
            + DB::table('deck_comments')->where('body', 'like', '%'.$text.'%')->count();
    }
}
