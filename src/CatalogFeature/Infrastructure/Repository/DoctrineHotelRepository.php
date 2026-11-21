<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\Repository\HotelRepositoryInterface;
use App\CatalogFeature\Domain\ValueObject\City;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\Hotel as HotelEntity;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\HotelDomainMapper;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Doctrine implementation of the domain repository port.
 */
final class DoctrineHotelRepository implements HotelRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HotelDomainMapper $mapper,
    ) {
    }

    public function ping(): bool
    {
        try {
            $this->entityManager->getConnection()->executeQuery('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function findByCity(City $city): array
    {
        $entities = $this->entityManager->getRepository(HotelEntity::class)
            ->findBy(['city' => $city->getValue()]);

        return array_map(
            fn (HotelEntity $entity): Hotel => $this->mapper->toDomain($entity),
            $entities,
        );
    }

    public function count(): int
    {
        return $this->entityManager->getRepository(HotelEntity::class)->count([]);
    }
}
