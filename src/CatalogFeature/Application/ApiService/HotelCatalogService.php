<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\ApiService;

use App\CatalogFeature\API\DTO\HotelDto;
use App\CatalogFeature\API\Service\HotelCatalogInterface;
use App\CatalogFeature\Application\DtoDomainMapper\HotelDtoMapper;
use App\CatalogFeature\Application\Model\HotelCatalogManager;

/**
 * Implementation of the Catalog feature's public port. Maps domain objects to
 * DTOs and never leaks domain entities across the feature boundary.
 */
final class HotelCatalogService implements HotelCatalogInterface
{
    public function __construct(
        private readonly HotelCatalogManager $manager,
        private readonly HotelDtoMapper $dtoMapper,
    ) {
    }

    public function ping(): bool
    {
        return $this->manager->ping();
    }

    public function listByCity(string $city): array
    {
        $hotels = $this->manager->listByCity($city);

        return array_map(
            fn ($hotel): HotelDto => $this->dtoMapper->toDto($hotel),
            $hotels,
        );
    }
}
