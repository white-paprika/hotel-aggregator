<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Repository\LwwWriteResult;

/**
 * What one write unit actually did — the transaction returns this record, so
 * post-commit work (like the LWW anomaly log) never needs to mutate caller
 * variables by reference.
 */
final class WriteExecution
{
    private function __construct(
        public readonly CanonicalWriteResult $outcome,
        public readonly ?LwwWriteResult $lwwResult,
        public readonly ?int $canonicalHotelId,
    ) {
    }

    public static function duplicate(): self
    {
        return new self(CanonicalWriteResult::duplicate(), null, null);
    }

    public static function succeeded(?LwwWriteResult $lwwResult, ?int $canonicalHotelId): self
    {
        return new self(CanonicalWriteResult::succeeded(), $lwwResult, $canonicalHotelId);
    }
}
