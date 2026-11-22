<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the terminal domain/data-failure record. Written by the
 * canonical writer's caller (the handler) when an event violates a canonical
 * invariant; read by humans/ops. Never replayed.
 */
interface IngestionFailureRepositoryInterface
{
    public function record(
        string $messageId,
        string $supplierCode,
        string $supplierHotelId,
        string $failureReason,
    ): string;
}
