<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Repository\SupplierRoomTypeLinkRepositoryInterface;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\SupplierRoomTypeLink as LinkEntity;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine implementation of the declared-vocabulary repository port.
 */
final class DoctrineSupplierRoomTypeLinkRepository implements SupplierRoomTypeLinkRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function find(string $supplierCode, string $roomTypeName): ?int
    {
        $entity = $this->entityManager->getRepository(LinkEntity::class)->find([
            'supplierCode' => $supplierCode,
            'supplierRoomTypeName' => $roomTypeName,
        ]);

        return $entity?->getCanonicalRoomTypeId();
    }
}
