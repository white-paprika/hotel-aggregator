<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Interactor;

use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\Repository\HotelRepositoryInterface;
use App\CatalogFeature\Domain\ValueObject\City;

/**
 * Use case: list canonical hotels in a city (FR-1).
 */
final class ListHotelsByCityInteractor
{
    public function __construct(private readonly HotelRepositoryInterface $hotelRepository)
    {
    }

    /**
     * @return Hotel[]
     */
    public function list(string $city): array
    {
        return $this->hotelRepository->findByCity(new City($city));
    }
}
