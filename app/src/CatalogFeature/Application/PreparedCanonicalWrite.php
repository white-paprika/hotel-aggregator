<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;

/**
 * The validated pair produced before any write: the locked link row plus the
 * golden record built from the event.
 */
final class PreparedCanonicalWrite
{
    public function __construct(
        public readonly SupplierHotelLinkState $link,
        public readonly CanonicalHotel $hotel,
    ) {
    }
}
