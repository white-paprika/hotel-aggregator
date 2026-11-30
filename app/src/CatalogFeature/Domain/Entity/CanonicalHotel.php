<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Entity;

use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Domain\ValueObject\GeoPoint;
use App\CatalogFeature\Domain\ValueObject\HotelId;
use App\CatalogFeature\Domain\ValueObject\StarRating;

/**
 * Canonical hotel (golden record). A pure domain entity: no framework or
 * persistence dependencies. Assembled only through {@see CanonicalHotelFactory}.
 */
final class CanonicalHotel
{
    /**
     * @param list<string> $photos
     */
    public function __construct(
        private readonly HotelId $id,
        private readonly string $name,
        private readonly City $city,
        private readonly ?string $address,
        private readonly ?string $normalizedAddress,
        private readonly GeoPoint $geoPoint,
        private readonly StarRating $starRating,
        private readonly ?string $description,
        private readonly ?string $checkInTime,
        private readonly ?string $checkOutTime,
        private readonly array $photos,
        private readonly string $primarySupplierCode,
        private readonly \DateTimeImmutable $updatedAt,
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

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function getNormalizedAddress(): ?string
    {
        return $this->normalizedAddress;
    }

    public function getGeoPoint(): GeoPoint
    {
        return $this->geoPoint;
    }

    public function getStarRating(): StarRating
    {
        return $this->starRating;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getCheckInTime(): ?string
    {
        return $this->checkInTime;
    }

    public function getCheckOutTime(): ?string
    {
        return $this->checkOutTime;
    }

    /**
     * @return list<string>
     */
    public function getPhotos(): array
    {
        return $this->photos;
    }

    public function getPrimarySupplierCode(): string
    {
        return $this->primarySupplierCode;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
