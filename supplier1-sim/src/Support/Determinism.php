<?php

declare(strict_types=1);

namespace Supplier1Sim\Support;

use DateTimeImmutable;
use DateTimeZone;

final class Determinism
{
    public static function crc32u(string $value): int
    {
        $crc = crc32($value);

        return $crc < 0 ? $crc + 0x100000000 : $crc;
    }

    public static function hotelId(int $index): string
    {
        return sprintf('S1-H-%06d', $index);
    }

    public static function roomId(int $hotelIndex, int $roomIndex): string
    {
        return sprintf('S1-R-%06d', $hotelIndex * 10 + $roomIndex);
    }

    public static function stars(string $hotelId): int
    {
        return 1 + (self::crc32u($hotelId) % 5);
    }

    public static function capacity(string $roomId): int
    {
        return 1 + (self::crc32u($roomId) % 4);
    }

    public static function pricePerNight(string $roomId): int
    {
        return self::crc32u($roomId) % 15000 + 5000;
    }

    public static function updatedAt(string $hotelId): DateTimeImmutable
    {
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z', new DateTimeZone('UTC'));

        return $base->modify('+' . (self::crc32u($hotelId) % 86400) . ' seconds');
    }

    public const CHECK_IN_TIME = '14:00';

    public const CHECK_OUT_TIME = '12:00';

    /**
     * @return array{lat: string, lng: string}
     */
    public static function coordinates(string $hotelId): array
    {
        return [
            'lat' => sprintf('%.4f', -90 + (self::crc32u($hotelId . ':lat') % 18000) / 100),
            'lng' => sprintf('%.4f', -180 + (self::crc32u($hotelId . ':lng') % 36000) / 100),
        ];
    }

    public static function description(string $city): string
    {
        return sprintf('A comfortable hotel located in %s.', $city);
    }

    /**
     * @return list<string>
     */
    public static function hotelPhotos(string $hotelId): array
    {
        return ['https://cdn.supplier1.test/hotels/' . $hotelId . '/exterior-1.jpg'];
    }
}
