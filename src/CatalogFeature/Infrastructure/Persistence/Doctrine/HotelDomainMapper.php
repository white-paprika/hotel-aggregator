<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine;

use App\CatalogFeature\Domain\Entity\Hotel as DomainHotel;
use App\CatalogFeature\Domain\Factory\HotelFactory;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\Hotel as HotelEntity;

/**
 * Maps between the Doctrine persistence model and the Domain entity.
 */
final class HotelDomainMapper
{
    public function __construct(private readonly HotelFactory $hotelFactory)
    {
    }

    public function toDomain(HotelEntity $entity): DomainHotel
    {
        return $this->hotelFactory->create(
            $entity->getId(),
            $entity->getName(),
            $entity->getCity(),
            $entity->getStarRating(),
            $entity->getLatitude(),
            $entity->getLongitude(),
        );
    }

    public function toEntity(DomainHotel $hotel): HotelEntity
    {
        $entity = new HotelEntity();
        $entity->setName($hotel->getName());
        $entity->setCity($hotel->getCity()->getValue());
        $entity->setStarRating($hotel->getStarRating()->getValue());
        $entity->setLatitude($hotel->getGeoPoint()->getLatitude());
        $entity->setLongitude($hotel->getGeoPoint()->getLongitude());

        return $entity;
    }
}
