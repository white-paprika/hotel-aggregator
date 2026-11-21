<?php

declare(strict_types=1);

namespace App\CatalogFeature\API\Service;

use App\CatalogFeature\API\DTO\HotelDto;

/**
 * The Catalog feature's public port. Other features depend on this interface,
 * never on the implementation or the domain.
 */
interface HotelCatalogInterface
{
    /**
     * Bare store connectivity check.
     */
    public function ping(): bool;

    /**
     * List canonical hotels by city (FR-1).
     *
     * @return HotelDto[]
     */
    public function listByCity(string $city): array;
}
