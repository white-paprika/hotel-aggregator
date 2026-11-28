<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

/**
 * Internal result of one batch attempt: either the success outcome, or the
 * exact DB step that failed and why. The public drain() reads this record —
 * no generic catch, the failure reason is data.
 */
final class DrainBatchResult
{
    private function __construct(
        public readonly ?DrainResult $result,
        public readonly ?string $failureReason,
    ) {
    }

    public static function success(DrainResult $result): self
    {
        return new self($result, null);
    }

    public static function failure(string $reason): self
    {
        return new self(null, $reason);
    }

    public function failed(): bool
    {
        return $this->result === null;
    }
}
