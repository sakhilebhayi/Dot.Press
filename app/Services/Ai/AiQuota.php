<?php

namespace App\Services\Ai;

use App\Models\AiUsageLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The daily AI quota, reserved atomically (EA-2, X-12). The quota is the number of a person's AiUsageLog rows today.
 * Reading that count and then calling the model let concurrent requests all pass the check. Now a call first reserves
 * its cost: inside one transaction (BEGIN IMMEDIATE on the production SQLite connection, so it holds the write lock
 * from the start) the count is read again and `cost` rows with status `pending` are inserted, which every later
 * reservation counts. The call then fills those rows with what happened (record) and gives back the ones it did not
 * use (release).
 *
 *   $r = AiQuota::reserve($user, 3, 'press_outline');  // null: the quota is used up
 *   try { ...; AiQuota::record($r, [...]); } finally { AiQuota::release($r); }
 */
final class AiQuota
{
    public const PENDING = 'pending';

    public static function dailyQuota(): int
    {
        return (int) config('ai.limits.daily_quota', 100);
    }

    public static function usedToday(int $userId): int
    {
        return AiUsageLog::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->whereDate('created_at', now()->toDateString())
            ->count();
    }

    public static function remaining(int $userId): int
    {
        return max(0, self::dailyQuota() - self::usedToday($userId));
    }

    /**
     * Reserves `$cost` quota units for one call, or returns null when fewer than that are left.
     *
     * @param  array<string, mixed>  $attributes  Stored on the pending rows (deck_id, ...).
     */
    public static function reserve(User|int $user, int $cost, string $action, array $attributes = []): ?AiQuotaReservation
    {
        $userId = $user instanceof User ? (int) $user->id : $user;
        $cost = max(1, $cost);

        return DB::transaction(function () use ($userId, $cost, $action, $attributes): ?AiQuotaReservation {
            // One reservation at a time for each person. SQLite has one writer anyway; elsewhere two requests at the same moment would both
            // count the same rows and both fit. The lock comes first, so that the count is read after it.
            User::query()->whereKey($userId)->lockForUpdate()->value('id');

            if (self::dailyQuota() - self::usedToday($userId) < $cost) {
                return null;
            }

            $ids = [];
            for ($i = 0; $i < $cost; $i++) {
                $ids[] = AiUsageLog::create([
                    ...$attributes,
                    'user_id' => $userId,
                    'action' => $action,
                    'provider' => (string) config('ai.provider', 'mock'),
                    'model' => config('ai.anthropic.model'),
                    'status' => self::PENDING,
                ])->id;
            }

            return new AiQuotaReservation($userId, $ids);
        });
    }

    /**
     * Writes one usage row: fills the next reserved row when there is one, creates a row otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function record(?AiQuotaReservation $reservation, array $attributes): AiUsageLog
    {
        $id = $reservation?->take();
        if ($id !== null) {
            $row = AiUsageLog::withoutGlobalScopes()->find($id);
            if ($row !== null) {
                $row->forceFill($attributes)->save();

                return $row;
            }
        }

        return AiUsageLog::create($attributes);
    }

    /** Gives back the reserved rows the call did not use. Safe to call more than once. */
    public static function release(?AiQuotaReservation $reservation): void
    {
        $ids = $reservation?->drain() ?? [];
        if ($ids !== []) {
            AiUsageLog::withoutGlobalScopes()->whereIn('id', $ids)->where('status', self::PENDING)->delete();
        }
    }
}
