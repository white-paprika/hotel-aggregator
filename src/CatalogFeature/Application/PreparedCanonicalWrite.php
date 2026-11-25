<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;

/**
 * The validated pair produced by the writer's construct-before-mutate step:
 * the locked link row plus the golden record built from the event. Produced
 * only before any write happens, so its existence guarantees nothing has been
 * half-written.
 */
final class PreparedCanonicalWrite
{
    public function __construct(
        public readonly SupplierHotelLinkState $link,
        public readonly CanonicalHotel $hotel,
    ) {
    }
}
