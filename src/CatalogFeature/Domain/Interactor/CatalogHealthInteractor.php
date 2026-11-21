<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Interactor;

use App\CatalogFeature\Domain\Repository\HotelRepositoryInterface;

/**
 * Use case: is the backing store reachable? Used by the /health endpoint.
 */
final class CatalogHealthInteractor
{
    public function __construct(private readonly HotelRepositoryInterface $hotelRepository)
    {
    }

    public function check(): bool
    {
        return $this->hotelRepository->ping();
    }
}
