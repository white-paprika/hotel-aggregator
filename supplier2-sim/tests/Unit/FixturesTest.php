<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Supplier2Sim\Fixture\Catalog;
use Supplier2Sim\Support\Determinism;

final class FixturesTest extends TestCase
{
    public function test_ids_follow_the_spec_formula(): void
    {
        self::assertSame('S2-H-00001', Determinism::hotelId(1));
        self::assertSame('S2-H-00123', Determinism::hotelId(123));
    }

    public function test_price_is_deterministic_and_in_range(): void
    {
        $hotelId = 'S2-H-00045';
        $roomType = 'Standard Twin';
        $crc = crc32($hotelId . ':' . $roomType);
        $crc = $crc < 0 ? $crc + 0x100000000 : $crc;
        $expected = $crc % 15000 + 5000;

        self::assertSame($expected, Determinism::pricePerNight($hotelId, $roomType));
        self::assertSame($expected, Determinism::pricePerNight($hotelId, $roomType));

        for ($index = 1; $index <= 40; $index++) {
            $price = Determinism::pricePerNight(Determinism::hotelId($index), 'Standard Twin');
            self::assertGreaterThanOrEqual(5000, $price);
            self::assertLessThanOrEqual(19999, $price);
        }
    }

    public function test_price_salt_shifts_deterministically(): void
    {
        $hotelId = 'S2-H-00001';
        $roomType = 'Standard Twin';
        $base = Determinism::pricePerNight($hotelId, $roomType);
        $salted = Determinism::pricePerNight($hotelId, $roomType, '2026-06-01T12:00:00Z');

        self::assertSame($salted, Determinism::pricePerNight($hotelId, $roomType, '2026-06-01T12:00:00Z'));
        self::assertNotSame($base, $salted);
        self::assertGreaterThanOrEqual(5000, $salted);
        self::assertLessThanOrEqual(19999, $salted);
    }

    public function test_stars_capacity_rooms_count_and_updated_at_are_derived_from_crc32(): void
    {
        $hotelId = Determinism::hotelId(7);
        $roomType = 'Superior King';
        $hotelCrc = crc32($hotelId);
        $hotelCrc = $hotelCrc < 0 ? $hotelCrc + 0x100000000 : $hotelCrc;
        $typeKey = $hotelId . ':' . $roomType;

        self::assertSame(1 + ($hotelCrc % 5), Determinism::stars($hotelId));
        self::assertSame(1 + (Determinism::crc32u($typeKey) % 4), Determinism::capacity($hotelId, $roomType));

        $roomsCount = Determinism::roomsCount($hotelId, $roomType);
        self::assertGreaterThanOrEqual(1, $roomsCount);
        self::assertLessThanOrEqual(10, $roomsCount);

        $updated = Determinism::updatedAt($hotelId);
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z');
        self::assertGreaterThanOrEqual($base, $updated);
        self::assertLessThan($base->modify('+86400 seconds'), $updated);
        self::assertSame($base->getTimestamp() + ($hotelCrc % 86400), $updated->getTimestamp());
    }

    public function test_catalog_row_is_stable_and_has_price(): void
    {
        $first = Catalog::hotel(1, 3);
        $second = Catalog::hotel(1, 3);

        self::assertSame($first, $second);
        self::assertSame('Ibis Moscow', $first['name']);
        self::assertSame('Saint Petersburg', Catalog::hotel(2, 1)['city']);
        self::assertSame('S2-H-00001', $first['supplier_hotel_id']);
        self::assertCount(3, $first['rooms']);
        self::assertSame('Standard Twin', $first['rooms'][0]['room_type_name']);
        self::assertSame(
            Determinism::pricePerNight('S2-H-00001', 'Standard Twin') . '.00',
            $first['rooms'][0]['price_per_night'],
        );
        self::assertGreaterThanOrEqual(1, $first['rooms'][0]['rooms_count']);
        self::assertStringContainsString('"price_per_night"', json_encode($first, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('supplier_room_id', json_encode($first, JSON_THROW_ON_ERROR));
    }

    public function test_hotel_has_deterministic_coordinates(): void
    {
        $first = Catalog::hotel(1, 3);

        self::assertArrayHasKey('lat', $first['coordinates']);
        self::assertArrayHasKey('lng', $first['coordinates']);
        self::assertSame($first['coordinates'], Catalog::hotel(1, 3)['coordinates']);
    }
}
