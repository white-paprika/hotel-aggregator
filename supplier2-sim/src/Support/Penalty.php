<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

final class Penalty
{
    public const GRACE_SECONDS = 300;
    public const AFTER_WINDOW_PERCENT = 30;

    /**
     * Five minutes after creation is always free. Otherwise free through
     * free_until (inclusive). After that the penalty is 30% of the total.
     *
     * @return array{penalty: string, status: string}
     */
    public function assess(int $now, int $createdAt, int $freeUntil, string $totalPrice): array
    {
        if (($now - $createdAt) <= self::GRACE_SECONDS || $now <= $freeUntil) {
            return [
                'penalty' => Money::fromRubles(0),
                'status' => 'cancelled',
            ];
        }

        return [
            'penalty' => Money::percent($totalPrice, self::AFTER_WINDOW_PERCENT),
            'status' => 'cancelled_with_penalty',
        ];
    }
}
