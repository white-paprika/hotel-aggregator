<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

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
        return sprintf('S2-H-%05d', $index);
    }

    public static function stars(string $hotelId): int
    {
        return 1 + (self::crc32u($hotelId) % 5);
    }

    /**
     * Supplier 2 has no per-room identity: every deterministic value is keyed
     * by (hotel_id, room_type).
     */
    private static function typeKey(string $hotelId, string $roomType): string
    {
        return $hotelId . ':' . $roomType;
    }

    public static function capacity(string $hotelId, string $roomType): int
    {
        return 1 + (self::crc32u(self::typeKey($hotelId, $roomType)) % 4);
    }

    public static function roomsCount(string $hotelId, string $roomType): int
    {
        return 1 + (self::crc32u(self::typeKey($hotelId, $roomType) . ':count') % 10);
    }

    /**
     * Base price has no salt. A regenerate supplies the current generated_at as
     * a salt, so the price shifts deterministically per generated_at value.
     */
    public static function pricePerNight(string $hotelId, string $roomType, ?string $salt = null): int
    {
        $key = self::typeKey($hotelId, $roomType);
        if ($salt !== null && $salt !== '') {
            $key .= ':' . $salt;
        }

        return self::crc32u($key) % 15000 + 5000;
    }

    public static function updatedAt(string $hotelId): DateTimeImmutable
    {
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z', new DateTimeZone('UTC'));

        return $base->modify('+' . (self::crc32u($hotelId) % 86400) . ' seconds');
    }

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
}
