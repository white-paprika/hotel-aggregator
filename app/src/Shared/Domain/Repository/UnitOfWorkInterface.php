<?php

declare(strict_types=1);

namespace App\Shared\Domain\Repository;

/**
 * Domain port for transactional scopes. The Application layer composes atomic
 * writes (raw snapshot + outbox row; claim + publish + mark; gate + canonical
 * rows) through this port instead of depending on the persistence technology
 * directly.
 *
 * Contract: transactional() does NOT nest. Calling it from inside another
 * transactional() will fail ("already an active transaction") — the Doctrine
 * implementation manages a single connection transaction, no savepoints. Compose
 * whole units in one call rather than nesting them; if a caller ever needs a
 * sub-transaction, add savepoint support to the implementation, not here.
 *
 * @template T
 */
interface UnitOfWorkInterface
{
    /**
     * @param callable(): T $operation
     *
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
