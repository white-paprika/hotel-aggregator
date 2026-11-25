<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

/**
 * Immutable geographic point. Coordinates are decimal strings (supplier contract
 * stores lat/lng as strings; we never do float math on them). Bounded by the
 * canonical_hotels.latitude/longitude columns (VARCHAR 20).
 */
final class GeoPoint
{
    private const COORD_PATTERN = '/^-?\d{1,3}(\.\d{1,15})?$/';

    public function __construct(
        private readonly string $latitude,
        private readonly string $longitude,
    ) {
        foreach (['Latitude' => $latitude, 'Longitude' => $longitude] as $label => $coordinate) {
            if (preg_match(self::COORD_PATTERN, $coordinate) !== 1) {
                throw new \InvalidArgumentException(sprintf(
                    '%s must be a decimal string like "55.7558" (max 20 chars), got "%s".',
                    $label,
                    $coordinate,
                ));
            }
        }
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
