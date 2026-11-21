<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the dedupe inbox: at-least-once → exactly-once.
 */
interface IngestionInboxRepositoryInterface
{
    /**
     * Atomically claims a message id. Returns false when it was already
     * consumed (the caller must no-op).
     */
    public function tryConsume(string $messageId): bool;
}
