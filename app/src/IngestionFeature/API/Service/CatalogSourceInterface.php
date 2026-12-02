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
     * How this supplier's catalog pages map to HTTP requests. The rate-limiter
     * decorator charges one token per request; the first page always makes at
     * least one request, so every pull is gated regardless of the shape.
     */
    public function pullShape(): PullShape;
}
