<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine implementation of the transactional-scope port.
 *
 * Manages the DBAL connection transaction directly instead of
 * EntityManager::wrapInTransaction(): that method closes the EntityManager on
 * ANY exception (it assumes a failed flush corrupted the unit of work), but
 * our repositories are raw SQL and business exceptions (e.g. a domain failure
 * inside the write unit) must not poison the manager for the next unit.
 *
 * Not re-entrant: beginTransaction() fails if a transaction is already active
 * (see UnitOfWorkInterface). No savepoints — compose whole units in one call.
 *
 * @template T
 * @implements UnitOfWorkInterface<T>
 */
final class DoctrineUnitOfWork implements UnitOfWorkInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param callable(): T $operation
     *
     * @return T
     */
    public function transactional(callable $operation): mixed
    {
        $connection = $this->entityManager->getConnection();

        $connection->beginTransaction();

        try {
            $result = $operation();

            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }
}
