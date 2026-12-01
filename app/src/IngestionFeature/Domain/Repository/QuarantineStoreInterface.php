<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

use App\IngestionFeature\Domain\QuarantinedRecord;

/**
 * The loud-rejection sink (policy: no silent truncation). A record that
 * violates the supplier contract is written here — full body preserved as an
 * object, slim index row for reconciliation — and is NOT ingested.
 *
 * Failure semantics: quarantine is a hard dependency of the reject path. If
 * the store throws, the pull fails (and is retried next window) rather than
 * silently dropping a record that could not be preserved.
 */
interface QuarantineStoreInterface
{
    public function record(QuarantinedRecord $record): void;
}
