<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\ValueObject\City;

/**
 * Domain port for hotel persistence. Implemented in the Infrastructure layer
 * (Doctrine); the domain never knows the storage.
 */
interface HotelRepositoryInterface
{
    /**
     * Bare connectivity probe (no schema required).
     */
    public function ping(): bool;

    /**
     * @return Hotel[]
     */
    public function findByCity(City $city): array;

    public function count(): int;
}
