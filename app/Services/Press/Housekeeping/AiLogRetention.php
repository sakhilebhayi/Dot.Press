<?php

namespace App\Services\Press\Housekeeping;

use App\Models\AiUsageLog;
use App\Services\Ai\AiQuota;

/**
 * EA-2 (X-12): the AI usage log keeps up to 5,000 characters of prompt and answer, which is deck content. After
 * DAYS days the texts are blanked; the row itself stays (action, status, token counts, time), because the daily quota
 * and any later billing count rows, not texts. Quota reservations left `pending` by a request that died are removed
 * after an hour.
 */
final class AiLogRetention
{
    public const DAYS = 90;

    private const SLICE = 500;

    public function prune(int $days = self::DAYS): int
    {
        $cutoff = now()->subDays(max(1, $days));
        $blanked = 0;

        do {
            $ids = AiUsageLog::withoutGlobalScopes()
                ->where('created_at', '<', $cutoff)
                ->where(fn ($q) => $q->whereNotNull('prompt')->orWhereNotNull('response')->orWhereNotNull('error_message'))
                ->orderBy('id')->limit(self::SLICE)->pluck('id');
            if ($ids->isNotEmpty()) {
                $blanked += AiUsageLog::withoutGlobalScopes()->whereIn('id', $ids)->update([
                    'prompt' => null, 'response' => null, 'error_message' => null,
                ]);
            }
        } while ($ids->count() === self::SLICE);

        // Quota reservations a crashed request never filled or gave back (AiQuota): after an hour they are gone.
        AiUsageLog::withoutGlobalScopes()->where('status', AiQuota::PENDING)->where('created_at', '<', now()->subHour())->delete();

        return $blanked;
    }
}
