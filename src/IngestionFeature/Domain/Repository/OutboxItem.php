<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * One pending outbox row claimed by the relay.
 */
final class OutboxItem
{
    public function __construct(
        public readonly string $id,
        public readonly string $payload,
    ) {
    }
}
