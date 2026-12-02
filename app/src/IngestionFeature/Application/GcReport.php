<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\IngestionFeature\Domain\Repository\BlobObject;

/**
 * Outcome of one GC sweep: what was scanned, kept (referenced or within the
 * grace period) and deleted (or would have been, in a dry run).
 */
final class GcReport
{
    public int $scanned = 0;

    public int $kept = 0;

    public int $deleted = 0;

    /** @var list<BlobObject> */
    public array $withinGrace = [];

    /** @var list<BlobObject> */
    public array $deletions = [];
}
