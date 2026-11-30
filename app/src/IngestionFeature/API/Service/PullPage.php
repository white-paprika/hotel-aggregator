<?php

declare(strict_types=1);

namespace App\IngestionFeature\API\Service;

use App\IngestionFeature\Domain\NormalizedHotel;

/**
 * One fetched supplier page: the normalized hotels plus the supplier's opaque
 * cursor for the NEXT page (null on the final page, or for cursor-less
 * suppliers like S2's full dump). The consumer persists nextCursor after the
 * page is durably written, so a re-run resumes where the last run stopped.
 */
final class PullPage
{
    /**
     * @param list<NormalizedHotel> $hotels
     */
    public function __construct(
        public readonly array $hotels,
        public readonly ?string $nextCursor,
    ) {
    }
}
