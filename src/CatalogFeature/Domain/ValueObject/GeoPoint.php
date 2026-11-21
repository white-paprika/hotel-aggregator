<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

/**
 * Immutable geographic point. Coordinates are decimal strings (supplier contract
 * stores lat/lng as strings; we never do float math on them).
 */
final class GeoPoint
{
    public function __construct(
        private readonly string $latitude,
        private readonly string $longitude,
    ) {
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
