<?php

declare(strict_types=1);

namespace Supplier1Sim\Support;

use DateTimeImmutable;

final class Dates
{
    public static function iso(int $unix): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $unix);
    }

    /**
     * Nights in the half-open interval [check_in, check_out).
     *
     * @return list<string>
     */
    public static function nights(DateTimeImmutable $checkIn, DateTimeImmutable $checkOut): array
    {
        $dates = [];
        for ($day = $checkIn; $day < $checkOut; $day = $day->modify('+1 day')) {
            $dates[] = $day->format('Y-m-d');
        }

        return $dates;
    }
}
