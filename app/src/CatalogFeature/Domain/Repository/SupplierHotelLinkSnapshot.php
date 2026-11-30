<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * One raw supplier-hotel snapshot for the batch upsert of the provenance
 * bridge (the pull writes a page of these in one statement).
 *
 * @param array<string, mixed> $rawPayload
 */
final class SupplierHotelLinkSnapshot
{
    /**
     * @param array<string, mixed> $rawPayload
     */
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $supplierHotelId,
        public readonly array $rawPayload,
    ) {
    }
}
