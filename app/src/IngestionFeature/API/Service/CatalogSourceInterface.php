<?php

declare(strict_types=1);

namespace App\IngestionFeature\API\Service;

/**
 * Port for pulling one supplier's catalog. A new supplier is a new adapter
 * behind this port; cross-cutting concerns (rate limit, cursor persistence)
 * wrap it as decorators.
 */
interface CatalogSourceInterface
{
    /**
     * Streams the catalog page by page. One yield = one fetched supplier page
     * (PullPage: hotels + the opaque next-page cursor).
     *
     * $cursor is the supplier-defined resume point persisted from the previous
     * run (S1: the keyset `since`; S3: the scroll offset; S2 ignores it). It
     * MUST be a lazy Generator: decorators gate each fetch with
     * rewind()/next(), which only works when the function body (the HTTP
     * calls) executes on advance — an eagerly-built iterable would fetch
     * before any token is granted.
     *
     * @return \Generator<PullPage>
     */
    public function pull(?string $cursor = null): \Generator;

    /**
     * Whether one page corresponds to one HTTP request. S1/S3 fetch a new
     * request per page (false); S2 serves the whole catalog in one streamed
     * response and its pages are slices of that single request (true). The
     * rate-limiter decorator uses this to decide the token granularity:
     * per page vs one per pull.
     */
    public function isSingleRequest(): bool;
}
