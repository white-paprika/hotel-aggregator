<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Port;

/**
 * Resolves which canonical hotel a supplier hotel belongs to. v1 is a
 * deterministic lookup over `supplier_hotel_links`; v2 adds a fuzzy identity
 * matcher behind the same port.
 */
interface HotelMatcher
{
    /**
     * @return int|null the linked canonical hotel id, or null when no link exists yet
     */
    public function match(string $supplierCode, string $supplierHotelId): ?int;
}
