<?php

declare(strict_types=1);

namespace App\IngestionFeature\API\Service;

use App\IngestionFeature\Domain\NormalizedHotel;

/**
 * Port for pulling one supplier's catalog. A new supplier is a new adapter
 * behind this port; cross-cutting concerns (rate limit) wrap it as decorators.
 */
interface CatalogSourceInterface
{
    /**
     * Streams the catalog page by page. One yield = one fetched supplier page.
     *
     * @return iterable<list<NormalizedHotel>>
     */
    public function pull(): iterable;
}
