<?php

namespace App\Services\Ai;

/** Quota units reserved by AiQuota::reserve: the ids of the pending AiUsageLog rows not yet used. */
final class AiQuotaReservation
{
    /** @param list<int> $ids */
    public function __construct(public readonly int $userId, private array $ids) {}

    public function take(): ?int
    {
        return array_shift($this->ids);
    }

    /** @return list<int> */
    public function drain(): array
    {
        $ids = $this->ids;
        $this->ids = [];

        return $ids;
    }

    public function left(): int
    {
        return count($this->ids);
    }
}
