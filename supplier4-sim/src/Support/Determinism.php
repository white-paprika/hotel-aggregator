<?php

declare(strict_types=1);

namespace Supplier4Sim\Support;

use DateTimeImmutable;
use DateTimeZone;

final class Determinism
{
    /** Media payloads land in [MIN_MEDIA_BYTES, MIN_MEDIA_BYTES + SPREAD). */
    public const MIN_MEDIA_BYTES = 5 * 1024 * 1024;

    public const MEDIA_SPREAD_BYTES = 5 * 1024 * 1024;

    public static function crc32u(string $value): int
    {
        $crc = crc32($value);

        return $crc < 0 ? $crc + 0x100000000 : $crc;
    }

    public static function hotelId(int $index): string
    {
        return sprintf('S4-H-%06d', $index);
    }

    public static function roomId(int $hotelIndex, int $roomIndex): string
    {
        return sprintf('S4-R-%06d', $hotelIndex * 10 + $roomIndex);
    }

    public static function stars(string $hotelId): int
    {
        return 1 + (self::crc32u($hotelId) % 5);
    }

    public static function capacity(string $roomId): int
    {
        return 1 + (self::crc32u($roomId) % 4);
    }

    public static function updatedAt(string $hotelId): DateTimeImmutable
    {
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z', new DateTimeZone('UTC'));

        return $base->modify('+' . (self::crc32u($hotelId) % 86400) . ' seconds');
    }

    /**
     * Every 10th hotel is "rich": its dump record carries a deterministic
     * 5-10 MiB media payload. The rule is index-based (not crc-based) so the
     * ~10% ratio holds exactly at any seed size.
     */
    public static function isRich(int $index): bool
    {
        return $index % 10 === 0;
    }

    /**
     * Deterministic pseudo-random media text, 5-10 MiB, unique per hotel.
     * A seed block derived from the hotel id is repeated to the target size —
     * cheap to build, stable across runs, and content-distinct per hotel
     * (different hotels never share a sha256, which matters for the
     * aggregator's content-addressed blob store).
     */
    public static function media(string $hotelId): string
    {
        $size = self::MIN_MEDIA_BYTES + (self::crc32u($hotelId . ':media') % self::MEDIA_SPREAD_BYTES);
        $seed = base64_encode(hash('sha256', $hotelId . ':media-block', true));

        return substr(str_repeat($seed, (int) ceil($size / strlen($seed))), 0, $size);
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
        return ['https://cdn.supplier4.test/hotels/' . $hotelId . '/exterior-1.jpg'];
    }
}
