<?php

return [
    /*
    | EA-2: while the owner's cron order pauses the scheduler's retention jobs (DOT_CRON_ESSENTIAL_ONLY, the default),
    | expired exports, the 14-day change log and old AI prompt texts are cleaned up after a signed-in request's
    | response, at most once an hour (App\Services\Press\Housekeeping\InlineHousekeeping). It never runs when the
    | scheduler runs those jobs (DOT_CRON_ESSENTIAL_ONLY=false). Set PRESS_INLINE_HOUSEKEEPING=false to switch it off.
    */
    'inline_housekeeping' => (bool) env('PRESS_INLINE_HOUSEKEEPING', true),
];
