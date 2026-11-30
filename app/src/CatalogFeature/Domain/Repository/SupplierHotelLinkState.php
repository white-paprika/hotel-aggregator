<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Read projection of one `supplier_hotel_links` row (pure domain record).
 */
final class SupplierHotelLinkState
{
    /**
     * @param array<string, mixed> $rawPayload
     */
    public function __construct(
        public readonly ?int $canonicalHotelId,
        public readonly array $rawPayload,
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
