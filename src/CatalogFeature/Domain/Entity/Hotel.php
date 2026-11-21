<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Entity;

use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Domain\ValueObject\GeoPoint;
use App\CatalogFeature\Domain\ValueObject\HotelId;
use App\CatalogFeature\Domain\ValueObject\StarRating;

/**
 * Canonical hotel (golden record). A pure domain entity: no framework or
 * persistence dependencies. Only reachable through {@see HotelFactory}.
 */
final class Hotel
{
    public function __construct(
        private readonly HotelId $id,
        private readonly string $name,
        private readonly City $city,
        private readonly StarRating $starRating,
        private readonly GeoPoint $geoPoint,
    ) {
    }

    public function getId(): HotelId
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCity(): City
    {
        return $this->city;
    }

    public function getStarRating(): StarRating
    {
        return $this->starRating;
    }

    public function getGeoPoint(): GeoPoint
    {
        return $this->geoPoint;
    }
}
