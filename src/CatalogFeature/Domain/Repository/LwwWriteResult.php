<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Result of the LWW write: Applied = fresher data written; StaleSkipped = the
 * stored row is newer and must not be clobbered; Inserted = the row was
 * MISSING and the upsert recreated it — on the already-linked branch that is
 * an anomaly (the FK should make it impossible) and the writer logs it.
 */
enum LwwWriteResult
{
    case Applied;
    case StaleSkipped;
    case Inserted;
}
