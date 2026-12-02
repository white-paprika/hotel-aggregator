<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Read projection of one `supplier_hotel_links` row (pure domain record).
 * Exactly one of $rawPayload / $rawPayloadRef is non-null (DB CHECK).
 */
final class SupplierHotelLinkState
{
    /**
     * @param array<string, mixed>|null $rawPayload
     */
    public function __construct(
        public readonly ?int $canonicalHotelId,
        public readonly ?array $rawPayload,
        public readonly ?RawPayloadRef $rawPayloadRef,
        public readonly string $matchMethod,
        public readonly string $confidenceScore,
        public readonly bool $isLocked,
    ) {
    }

    public function hasCanonical(): bool
    {
        return $this->canonicalHotelId !== null;
    }
}
