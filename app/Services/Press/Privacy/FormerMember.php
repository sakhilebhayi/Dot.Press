<?php

namespace App\Services\Press\Privacy;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * EA-8 (R1-05): when an account is deleted, the records that stay with other people stop naming the person. Called
 * inside the deletion transaction, before the user row goes, so a failed deletion leaves every name as it was.
 *
 *  - deck activity: a share given to or taken from the person ("shared with <name>") and a review requested of them
 *    ("review requested from <name>") read "Former member";
 *  - other people's notifications: "<name> mentioned you / shared / asked / decided" read "Former member", and a
 *    mention keeps no excerpt of the comment (the comment itself is deleted with the account);
 *  - other people's comments: an @mention of the person reads "@Former member";
 *  - the person's own notifications are deleted (notifications have no foreign key to cascade).
 *
 * Ids stay, so counts and links keep working; only the name and the person's words go.
 */
final class FormerMember
{
    public const NAME = 'Former member';

    public static function scrub(User $user): void
    {
        $id = (int) $user->id;

        DB::table('deck_activity')->where('meta->user_id', $id)->whereNotNull('meta->name')
            ->update(['meta->name' => self::NAME]);

        $reviews = DB::table('deck_reviews')->where('reviewer_id', $id)->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach (array_chunk($reviews, 500) as $chunk) {
            DB::table('deck_activity')->where('event', 'review.requested')->whereIn('meta->review_id', $chunk)
                ->update(['meta->reviewer' => self::NAME]);
        }

        DB::table('notifications')->where('data->by->id', $id)->update(['data->by->name' => self::NAME]);
        DB::table('notifications')->where('data->by->id', $id)->where('data->kind', 'deck.mention')->update(['data->excerpt' => null]);
        DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $id)->delete();

        $pattern = '/@\[[^\]\r\n]{1,80}\]\('.$id.'\)/u';
        DB::table('deck_comments')->where('user_id', '!=', $id)->where('body', 'like', '%]('.$id.')%')->orderBy('id')
            ->select(['id', 'body'])->get()
            ->each(function (object $comment) use ($pattern, $id): void {
                $body = (string) preg_replace($pattern, '@['.self::NAME.']('.$id.')', (string) $comment->body);
                if ($body !== $comment->body) {
                    DB::table('deck_comments')->where('id', $comment->id)->update(['body' => $body]);
                }
            });
    }
}
