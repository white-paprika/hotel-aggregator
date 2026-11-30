<?php

declare(strict_types=1);

namespace Supplier1Sim\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Supplier1Sim\Fixture\Catalog;
use Supplier1Sim\Support\Determinism;

final class FixturesTest extends TestCase
{
    public function test_ids_follow_the_spec_formula(): void
    {
        self::assertSame('S1-H-000001', Determinism::hotelId(1));
        self::assertSame('S1-H-000123', Determinism::hotelId(123));
        self::assertSame('S1-H-1000000', Determinism::hotelId(1_000_000));
        self::assertSame('S1-R-000010', Determinism::roomId(1, 0));
        self::assertSame('S1-R-000456', Determinism::roomId(45, 6));
        self::assertSame('S1-R-10000002', Determinism::roomId(1_000_000, 2));
    }

    public function test_price_is_deterministic_and_in_range(): void
    {
        $roomId = 'S1-R-000456';
        $crc = crc32($roomId);
        $crc = $crc < 0 ? $crc + 0x100000000 : $crc;
        $expected = $crc % 15000 + 5000;

        self::assertSame($expected, Determinism::pricePerNight($roomId));
        self::assertSame($expected, Determinism::pricePerNight($roomId));

        for ($index = 1; $index <= 40; $index++) {
            $price = Determinism::pricePerNight(Determinism::roomId($index, 0));
            self::assertGreaterThanOrEqual(5000, $price);
            self::assertLessThanOrEqual(19999, $price);
        }
    }

    public function test_stars_capacity_and_updated_at_are_derived_from_crc32(): void
    {
        $hotelId = Determinism::hotelId(7);
        $roomId = Determinism::roomId(7, 1);
        $hotelCrc = crc32($hotelId);
        $hotelCrc = $hotelCrc < 0 ? $hotelCrc + 0x100000000 : $hotelCrc;
        $roomCrc = crc32($roomId);
        $roomCrc = $roomCrc < 0 ? $roomCrc + 0x100000000 : $roomCrc;

        self::assertSame(1 + ($hotelCrc % 5), Determinism::stars($hotelId));
        self::assertSame(1 + ($roomCrc % 4), Determinism::capacity($roomId));
        self::assertGreaterThanOrEqual(1, Determinism::stars($hotelId));
        self::assertLessThanOrEqual(5, Determinism::stars($hotelId));
        self::assertGreaterThanOrEqual(1, Determinism::capacity($roomId));
        self::assertLessThanOrEqual(4, Determinism::capacity($roomId));

        $updated = Determinism::updatedAt($hotelId);
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z');
        self::assertGreaterThanOrEqual($base, $updated);
        self::assertLessThan($base->modify('+86400 seconds'), $updated);
        self::assertSame($base->getTimestamp() + ($hotelCrc % 86400), $updated->getTimestamp());
    }

    public function test_catalog_row_is_stable_and_has_no_price(): void
    {
        $first = Catalog::hotel(1, 3);
        $second = Catalog::hotel(1, 3);

        self::assertSame($first, $second);
        self::assertSame('Hotel 1 Moscow', $first['name']);
        self::assertSame('Saint Petersburg', Catalog::hotel(2, 1)['city']);
        self::assertSame('S1-H-000001', $first['supplier_hotel_id']);
        self::assertCount(3, $first['rooms']);
        self::assertStringNotContainsString('"price"', json_encode($first, JSON_THROW_ON_ERROR));
    }

    public function test_static_hotel_fields_are_deterministic(): void
    {
        $first = Catalog::hotel(1, 3);
        $second = Catalog::hotel(1, 3);

        self::assertSame($first['coordinates'], $second['coordinates']);
        self::assertArrayHasKey('lat', $first['coordinates']);
        self::assertArrayHasKey('lng', $first['coordinates']);
        self::assertSame('14:00', $first['check_in_time']);
        self::assertSame('12:00', $first['check_out_time']);
        self::assertSame('A comfortable hotel located in Moscow.', $first['description']);
        self::assertNotEmpty($first['photos']);
        self::assertNotEmpty($first['rooms'][0]['amenities']);
    }
}
