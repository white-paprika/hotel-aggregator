<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\DtoDomainMapper;

use App\CatalogFeature\API\DTO\HotelDto;
use App\CatalogFeature\Domain\Entity\Hotel;

/**
 * Maps a domain Hotel to its cross-boundary DTO. Kept in the Application layer
 * so the API DTO never leaks into the Domain.
 */
final class HotelDtoMapper
{
    public function toDto(Hotel $hotel): HotelDto
    {
        return new HotelDto(
            $hotel->getId()->getValue(),
            $hotel->getName(),
            $hotel->getCity()->getValue(),
            $hotel->getStarRating()->getValue(),
            $hotel->getGeoPoint()->getLatitude(),
            $hotel->getGeoPoint()->getLongitude(),
        );
    }
}
