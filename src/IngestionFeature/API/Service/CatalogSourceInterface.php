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
     * MUST be a lazy Generator: decorators gate each fetch with
     * rewind()/next(), which only works when the function body (the HTTP
     * calls) executes on advance — an eagerly-built iterable would fetch
     * before any token is granted.
     *
     * @return \Generator<list<NormalizedHotel>>
     */
    public function pull(): \Generator;
}
