<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Factory;

use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Domain\ValueObject\GeoPoint;
use App\CatalogFeature\Domain\ValueObject\HotelId;
use App\CatalogFeature\Domain\ValueObject\StarRating;

/**
 * Single place where a Hotel is assembled from primitives.
 */
final class HotelFactory
{
    public function create(
        ?int $id,
        string $name,
        string $city,
        int $starRating,
        string $latitude,
        string $longitude,
    ): Hotel {
        return new Hotel(
            new HotelId($id),
            $name,
            new City($city),
            new StarRating($starRating),
            new GeoPoint($latitude, $longitude),
        );
    }
}
