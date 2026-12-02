<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * One raw supplier-hotel snapshot for the batch upsert of the provenance
 * bridge (the pull writes a page of these in one statement).
 *
 * Exactly one of $rawPayload / $rawPayloadRef is non-null: small snapshots
 * stay inline, huge ones (S4) are tiered into the blob store and referenced.
 */
final class SupplierHotelLinkSnapshot
{
    /**
     * @param array<string, mixed>|null $rawPayload
     */
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $supplierHotelId,
        public readonly ?array $rawPayload = null,
        public readonly ?RawPayloadRef $rawPayloadRef = null,
    ) {
    }
}
