<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Where a legal raw snapshot lives: inline in Postgres or tiered into the
 * blob store. This is a STORAGE policy, deliberately separate from
 * SupplierContract (which decides legality): any record that survives the
 * contract gate and exceeds the inline threshold is tiered, whichever
 * supplier sent it. Today only S4's contract leaves room between "too big to
 * inline" and "too big to accept" — S1–S3 reject everything above 256 KiB
 * before this policy is consulted.
 */
final class SnapshotTierPolicy
{
    public function __construct(private readonly int $inlineThresholdBytes)
    {
    }

    public function isTiered(int $bodyBytes): bool
    {
        return $bodyBytes > $this->inlineThresholdBytes;
    }
}
