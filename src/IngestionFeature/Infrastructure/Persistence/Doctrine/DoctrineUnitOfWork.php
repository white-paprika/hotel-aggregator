<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Persistence\Doctrine;

use App\IngestionFeature\Domain\Repository\UnitOfWorkInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine implementation of the transactional-scope port.
 */
final class DoctrineUnitOfWork implements UnitOfWorkInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function transactional(callable $operation): mixed
    {
        return $this->entityManager->wrapInTransaction($operation);
    }
}
