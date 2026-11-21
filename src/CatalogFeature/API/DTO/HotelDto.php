<?php

declare(strict_types=1);

namespace App\CatalogFeature\API\DTO;

/**
 * Read model returned across the Catalog feature boundary.
 */
final class HotelDto
{
    public function __construct(
        private readonly ?int $id,
        private readonly string $name,
        private readonly string $city,
        private readonly int $starRating,
        private readonly string $latitude,
        private readonly string $longitude,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getStarRating(): int
    {
        return $this->starRating;
    }

    public function getLatitude(): string
    {
        return $this->latitude;
    }

    public function getLongitude(): string
    {
        return $this->longitude;
    }
}
