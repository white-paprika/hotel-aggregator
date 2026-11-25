<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\Exception\InvalidCanonicalHotelDataException;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use PHPUnit\Framework\TestCase;

final class CanonicalHotelFactoryTest extends TestCase
{
    public function testAssemblesHotelFromPrimitives(): void
    {
        $factory = new CanonicalHotelFactory();

        $hotel = $factory->create(
            1,
            'Grand Moscow',
            'Moscow',
            '12 Moscow Street',
            '12 moscow street',
            '55.7558',
            '37.6173',
            4,
            'A comfortable hotel.',
            '14:00',
            '12:00',
            ['https://cdn.supplier1.test/hotels/1/exterior-1.jpg'],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );

        self::assertSame(1, $hotel->getId()->getValue());
        self::assertSame('Grand Moscow', $hotel->getName());
        self::assertSame('Moscow', $hotel->getCity()->getValue());
        self::assertSame(4, $hotel->getStarRating()->getValue());
        self::assertSame('55.7558', $hotel->getGeoPoint()->getLatitude());
        self::assertSame('s1', $hotel->getPrimarySupplierCode());
        self::assertSame('2026-01-01T00:10:03+00:00', $hotel->getUpdatedAt()->format(\DateTimeInterface::ATOM));
    }

    public function testRejectsOutOfRangeStarRatingAsDataException(): void
    {
        $factory = new CanonicalHotelFactory();

        $this->expectException(InvalidCanonicalHotelDataException::class);

        $factory->create(
            null,
            'Bad Hotel',
            'Moscow',
            null,
            null,
            '55.7',
            '37.6',
            99, // violates the 1..5 invariant in StarRating
            null,
            null,
            null,
            [],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );
    }

    /**
     * A2: values beyond the column bounds must be terminal data failures with a
     * readable reason — never a "value too long" DB error that retries forever.
     */
    public function testRejectsOverlongNameAsDataException(): void
    {
        $this->expectException(InvalidCanonicalHotelDataException::class);
        $this->expectExceptionMessage('Hotel name exceeds 255 characters');

        (new CanonicalHotelFactory())->create(
            null,
            str_repeat('x', 256),
            'Moscow',
            null,
            null,
            '55.7',
            '37.6',
            4,
            null,
            null,
            null,
            [],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );
    }

    public function testRejectsEmptyCityAsDataException(): void
    {
        $this->expectException(InvalidCanonicalHotelDataException::class);
        $this->expectExceptionMessage('City must not be empty');

        (new CanonicalHotelFactory())->create(
            null,
            'Hotel',
            '   ',
            null,
            null,
            '55.7',
            '37.6',
            4,
            null,
            null,
            null,
            [],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );
    }

    public function testRejectsMalformedCoordinatesAsDataException(): void
    {
        $this->expectException(InvalidCanonicalHotelDataException::class);
        $this->expectExceptionMessage('must be a decimal string');

        (new CanonicalHotelFactory())->create(
            null,
            'Hotel',
            'Moscow',
            null,
            null,
            '55,7', // comma, not a dot
            '37.6',
            4,
            null,
            null,
            null,
            [],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );
    }

    public function testRejectsMalformedCheckInTimeAsDataException(): void
    {
        $this->expectException(InvalidCanonicalHotelDataException::class);
        $this->expectExceptionMessage('expected HH:MM');

        (new CanonicalHotelFactory())->create(
            null,
            'Hotel',
            'Moscow',
            null,
            null,
            '55.7',
            '37.6',
            4,
            null,
            '9:00', // single-digit hour
            null,
            [],
            's1',
            new \DateTimeImmutable('2026-01-01T00:10:03Z'),
        );
    }
}
