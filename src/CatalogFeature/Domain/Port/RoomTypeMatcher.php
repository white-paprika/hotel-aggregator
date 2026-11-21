<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Port;

use App\CatalogFeature\Domain\Exception\UnknownRoomTypeException;

/**
 * Resolves a supplier room-type name to a canonical room type. Deterministic
 * lookup over the supplier-declared vocabulary — never fuzzy.
 */
interface RoomTypeMatcher
{
    /**
     * @throws UnknownRoomTypeException when the declared vocabulary has no entry
     */
    public function match(string $supplierCode, string $roomTypeName): int;
}
