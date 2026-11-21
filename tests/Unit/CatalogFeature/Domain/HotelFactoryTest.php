<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\Factory\HotelFactory;
use PHPUnit\Framework\TestCase;

final class HotelFactoryTest extends TestCase
{
    public function testAssemblesHotelFromPrimitives(): void
    {
        $hotel = (new HotelFactory())->create(1, 'Grand Moscow', 'Moscow', 4, '55.7558', '37.6173');

        self::assertSame(1, $hotel->getId()->getValue());
        self::assertSame('Grand Moscow', $hotel->getName());
        self::assertSame('Moscow', $hotel->getCity()->getValue());
        self::assertSame(4, $hotel->getStarRating()->getValue());
        self::assertSame('55.7558', $hotel->getGeoPoint()->getLatitude());
        self::assertSame('37.6173', $hotel->getGeoPoint()->getLongitude());
    }
}
