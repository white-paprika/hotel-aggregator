<?php

declare(strict_types=1);

namespace App\IngestionFeature\API\Service;

/**
 * How one supplier's catalog pages relate to HTTP requests:
 *
 * - PerPage: each page is fetched with its own request (S1 jsonl `since`,
 *   S3 scroll) — every page costs one rate-limiter token.
 * - PerPull: the whole catalog arrives in one streamed response and pages
 *   are client-side slices (S2 XML dump) — the single request is charged to
 *   the first page; pages after it cost nothing.
 */
enum PullShape
{
    case PerPage;
    case PerPull;

    /**
     * How many requests fetching the next page makes. The first page always
     * makes at least one — that is what gates every pull; a PerPull source
     * reuses that request for every later page.
     */
    public function requestsForNextPage(bool $isFirstPage): int
    {
        if ($isFirstPage) {
            return 1;
        }

        return $this === self::PerPage ? 1 : 0;
    }
}
