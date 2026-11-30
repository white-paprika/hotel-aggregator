<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

/**
 * Outcome of one drain, as seen by the caller: how many rows were claimed,
 * how each was classified, and whether the drain failed (a send failed
 * fail-fast, or a DB step threw — the reason distinguishes the latter).
 */
final class DrainResult
{
    private function __construct(
        public readonly int $claimed,
        public readonly int $sent,
        public readonly int $dropped,
        public readonly bool $failed,
        public readonly ?string $failureReason,
    ) {
    }

    /**
     * Healthy idle: nothing claimable, nothing failed.
     */
    public static function nothing(): self
    {
        return new self(0, 0, 0, false, null);
    }

    public static function of(int $claimed, int $sent, int $dropped, bool $failed): self
    {
        return new self($claimed, $sent, $dropped, $failed, null);
    }

    /**
     * A DB step failed (claim/renew/mark) — nothing was claimed in this drain.
     */
    public static function failure(string $reason): self
    {
        return new self(0, 0, 0, true, $reason);
    }

    public function isEmpty(): bool
    {
        return $this->claimed === 0;
    }
}
