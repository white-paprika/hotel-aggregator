<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Domain port for the supplier-declared room-type vocabulary.
 */
interface SupplierRoomTypeLinkRepositoryInterface
{
    /**
     * @return int|null the canonical room type id, or null when the name is not declared
     */
    public function find(string $supplierCode, string $roomTypeName): ?int;
}
