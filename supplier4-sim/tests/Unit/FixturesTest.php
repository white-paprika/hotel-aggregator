<?php

declare(strict_types=1);

namespace Supplier4Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier4Sim\Fixture\Catalog;
use Supplier4Sim\Support\Determinism;

final class FixturesTest extends TestCase
{
    public function test_hotel_is_deterministic(): void
    {
        $first = Catalog::hotel(7, 3);
        $second = Catalog::hotel(7, 3);

        self::assertSame($first, $second);
        self::assertSame('S4-H-000007', $first['supplier_hotel_id']);
        self::assertArrayNotHasKey('media', $first);
    }

    public function test_every_tenth_hotel_is_rich_with_media_in_size_bounds(): void
    {
        for ($index = 1; $index <= 30; $index++) {
            $hotel = Catalog::hotel($index, 3);
            $isRich = $index % 10 === 0;

            if (!$isRich) {
                self::assertArrayNotHasKey('media', $hotel, "hotel {$index} should be normal");
                continue;
            }

            self::assertArrayHasKey('media', $hotel, "hotel {$index} should be rich");
            $size = strlen($hotel['media']);
            self::assertGreaterThanOrEqual(Determinism::MIN_MEDIA_BYTES, $size);
            self::assertLessThan(
                Determinism::MIN_MEDIA_BYTES + Determinism::MEDIA_SPREAD_BYTES,
                $size,
            );
        }
    }

    public function test_media_is_unique_per_hotel_and_stable(): void
    {
        $a = Catalog::hotel(10, 1)['media'];
        $b = Catalog::hotel(20, 1)['media'];

        self::assertNotSame($a, $b, 'different hotels must not share a sha256 identity');
        self::assertSame($a, Catalog::hotel(10, 1)['media'], 'media must be deterministic across runs');
    }

    public function test_rich_ratio_is_exactly_ten_percent(): void
    {
        $rich = 0;
        $total = 40;
        for ($index = 1; $index <= $total; $index++) {
            if (Determinism::isRich($index)) {
                $rich++;
            }
        }

        self::assertSame(4, $rich);
    }
}
