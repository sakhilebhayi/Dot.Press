<?php

namespace App\Notifications\Channels;

/**
 * A notification whose repeats fold into one notification-centre row (R3-08). The database channel looks for a row of
 * the same type for the same person, younger than the window, whose data matches coalesceKey(); if it finds one it
 * replaces that row's data with coalesce(old, new), marks it unread and moves it to now, instead of inserting another.
 */
interface CoalescesInDatabase
{
    /** @return array<string, int|string> data paths (`by->id` for nested) and the values a row must carry to be folded into */
    public function coalesceKey(object $notifiable): array;

    public function coalesceWindowSeconds(): int;

    /**
     * @param  array<string, mixed>  $old  the existing row's data
     * @param  array<string, mixed>  $new  this notification's data
     * @return array<string, mixed>
     */
    public function coalesce(array $old, array $new): array;
}
