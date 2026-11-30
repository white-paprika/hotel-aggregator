<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

/**
 * Inner (raw) result of one batch attempt: the tallies, or the exact DB step
 * that failed and why. The public drain() maps this INTO the outer DrainResult
 * — the inner record never contains the outer one.
 */
final class DrainBatchResult
{
    private function __construct(
        public readonly int $claimed,
        public readonly int $reclaimed,
        public readonly int $sent,
        public readonly int $dropped,
        public readonly bool $failed,
        public readonly ?string $failureReason,
    ) {
    }

    public static function success(int $claimed, int $reclaimed, int $sent, int $dropped, bool $failed): self
    {
        return new self($claimed, $reclaimed, $sent, $dropped, $failed, null);
    }

    public static function failure(string $reason): self
    {
        return new self(0, 0, 0, 0, false, $reason);
    }

    public function failed(): bool
    {
        return $this->failureReason !== null;
    }
}
