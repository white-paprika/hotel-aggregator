<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Matcher;

use App\CatalogFeature\Domain\Port\HotelMatcher;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;

/**
 * v1 deterministic hotel matching: a plain lookup over the provenance bridge.
 * A v2 fuzzy matcher implements the same port.
 */
final class DeterministicHotelMatcher implements HotelMatcher
{
    public function __construct(private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository)
    {
    }

    public function match(string $supplierCode, string $supplierHotelId): ?int
    {
        return $this->supplierHotelLinkRepository->find($supplierCode, $supplierHotelId)?->canonicalHotelId;
    }
}
