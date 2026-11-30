<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

use InvalidArgumentException;

final class Money
{
    public const CURRENCY = 'RUB';

    public static function fromRubles(int $rubles): string
    {
        return $rubles . '.00';
    }

    public static function percent(string $amount, int $percent): string
    {
        if (!preg_match('/^(\d+)\.(\d{2})$/', $amount, $matches)) {
            throw new InvalidArgumentException('Money must be a non-negative 2-decimal string.');
        }

        $cents = ((int) $matches[1]) * 100 + (int) $matches[2];
        $penalty = (int) round($cents * $percent / 100);

        return intdiv($penalty, 100) . '.' . str_pad((string) ($penalty % 100), 2, '0', STR_PAD_LEFT);
    }
}
