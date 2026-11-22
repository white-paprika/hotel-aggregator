<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * Domain port for transactional scopes. The Application layer composes atomic
 * writes (raw snapshot + outbox row; claim + publish + mark) through this port
 * instead of depending on the persistence technology directly.
 */
interface UnitOfWorkInterface
{
    public function transactional(callable $operation): mixed;
}
