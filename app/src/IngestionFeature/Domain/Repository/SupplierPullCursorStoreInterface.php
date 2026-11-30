<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * The per-supplier pull frontier: the opaque cursor the supplier understands
 * for the NEXT page (S1 keyset `since`, S3 scroll offset). Persisted after a
 * page is durably written, so a re-run resumes where the last run stopped —
 * without it, slow-cadence paginated pulls would re-fetch page 1 forever.
 */
interface SupplierPullCursorStoreInterface
{
    public function get(string $supplierCode): ?string;

    public function set(string $supplierCode, string $cursor): void;
}
