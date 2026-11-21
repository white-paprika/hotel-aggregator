<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine;

use App\CatalogFeature\Domain\Entity\CanonicalHotel as DomainHotel;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\CanonicalHotel as HotelEntity;

/**
 * Maps between the Doctrine persistence model and the Domain entity.
 */
final class CanonicalHotelDomainMapper
{
    public function __construct(private readonly CanonicalHotelFactory $factory)
    {
    }

    public function toDomain(HotelEntity $entity): DomainHotel
    {
        return $this->factory->create(
            $entity->getId(),
            $entity->getName(),
            $entity->getCity(),
            $entity->getAddress(),
            $entity->getNormalizedAddress(),
            $entity->getLatitude(),
            $entity->getLongitude(),
            $entity->getStarRating(),
            $entity->getDescription(),
            $entity->getCheckInTime(),
            $entity->getCheckOutTime(),
            $entity->getPhotos(),
            $entity->getPrimarySupplierCode(),
            \DateTimeImmutable::createFromInterface($entity->getUpdatedAt()),
        );
    }
}
