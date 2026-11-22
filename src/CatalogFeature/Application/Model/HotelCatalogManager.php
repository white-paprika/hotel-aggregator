<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\Model;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\Interactor\CatalogHealthInteractor;
use App\CatalogFeature\Domain\Interactor\ListHotelsByCityInteractor;

/**
 * Internal orchestrator (Application layer only). Delegates use cases to the
 * domain interactors. Not part of the feature's public API.
 */
final class HotelCatalogManager
{
    public function __construct(
        private readonly CatalogHealthInteractor $healthInteractor,
        private readonly ListHotelsByCityInteractor $listHotelsInteractor,
    ) {
    }

    public function ping(): bool
    {
        return $this->healthInteractor->check();
    }

    /**
     * @return CanonicalHotel[]
     */
    public function listByCity(string $city): array
    {
        return $this->listHotelsInteractor->list($city);
    }
}
