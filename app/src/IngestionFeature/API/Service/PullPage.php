<?php

declare(strict_types=1);

namespace App\IngestionFeature\API\Service;

use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectedRecord;

/**
 * One fetched supplier page: the normalized hotels plus the supplier's opaque
 * cursor for the NEXT page (null on the final page, or for cursor-less
 * suppliers like S2's full dump). The consumer persists nextCursor after the
 * page is durably written, so a re-run resumes where the last run stopped.
 *
 * `rejected` carries the records the adapter could not normalize — classified
 * per-record (never skipped), so the pull quarantines them under the same
 * reason taxonomy as contract violations. The cursor may safely advance past
 * them: every record behind the frontier is either canonicalized or
 * quarantined.
 */
final class PullPage
{
    /**
     * @param list<NormalizedHotel> $hotels
     * @param list<RejectedRecord>  $rejected
     */
    public function __construct(
        public readonly array $hotels,
        public readonly ?string $nextCursor,
        public readonly array $rejected = [],
    ) {
    }
}
