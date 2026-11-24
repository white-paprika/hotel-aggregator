<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Factory;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Exception\InvalidCanonicalHotelDataException;
use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Domain\ValueObject\GeoPoint;
use App\CatalogFeature\Domain\ValueObject\HotelId;
use App\CatalogFeature\Domain\ValueObject\StarRating;

/**
 * Single place where a CanonicalHotel is assembled from primitives.
 */
final class CanonicalHotelFactory
{
    /**
     * @param list<string> $photos
     *
     * @throws InvalidCanonicalHotelDataException when the data violates a canonical invariant
     */
    public function create(
        ?int $id,
        string $name,
        string $city,
        ?string $address,
        ?string $normalizedAddress,
        string $latitude,
        string $longitude,
        int $starRating,
        ?string $description,
        ?string $checkInTime,
        ?string $checkOutTime,
        array $photos,
        string $primarySupplierCode,
        \DateTimeImmutable $updatedAt,
    ): CanonicalHotel {
        try {
            return new CanonicalHotel(
                new HotelId($id),
                $name,
                new City($city),
                $address,
                $normalizedAddress,
                new GeoPoint($latitude, $longitude),
                new StarRating($starRating),
                $description,
                $checkInTime,
                $checkOutTime,
                $photos,
                $primarySupplierCode,
                $updatedAt,
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidCanonicalHotelDataException($e->getMessage(), 0, $e);
        }
    }
}
