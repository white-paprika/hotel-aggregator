<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

use App\CatalogFeature\Domain\Exception\TerminalReason;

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
        TerminalReason $kind,
        string $failureReason,
        \DateTimeImmutable $eventUpdatedAt,
    ): string;

    /**
     * Lifecycle: an event for the same supplier hotel was written
     * successfully, so failures about OLDER data are resolved. The guard
     * compares supplier timestamps (event_updated_at < $updatedAt): a newer
     * failure about newer data survives, and a success older than the
     * failure never clears it. Returns the number of rows resolved (0 in the
     * common case).
     */
    public function markResolved(string $supplierCode, string $supplierHotelId, \DateTimeImmutable $updatedAt): int;
}
