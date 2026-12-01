<?php

return [
    /*
    | EA-2: while the owner's cron order pauses the scheduler's retention jobs (DOT_CRON_ESSENTIAL_ONLY, the default),
    | expired exports, the 14-day change log and old AI prompt texts are cleaned up after a signed-in request's
    | response, at most once an hour (App\Services\Press\Housekeeping\InlineHousekeeping). It never runs when the
    | scheduler runs those jobs (DOT_CRON_ESSENTIAL_ONLY=false). Set PRESS_INLINE_HOUSEKEEPING=false to switch it off.
    */
    'inline_housekeeping' => (bool) env('PRESS_INLINE_HOUSEKEEPING', true),

    /*
    | EA-4 E-06: at most this many mention emails per recipient per deck per hour. Mentions past the cap still reach the
    | person's notification centre; only the email is held back, so a run of comments cannot flood an inbox.
    */
    'mention_mails_per_deck_per_hour' => (int) env('PRESS_MENTION_MAILS_PER_HOUR', 5),
];
