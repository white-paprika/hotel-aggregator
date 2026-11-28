<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

/**
 * Outcome of one drain: how many rows were claimed, and how each row was
 * classified. The counters are emitted from this record, so the relay loop
 * never mixes bookkeeping into the publish flow.
 */
final class DrainResult
{
    private function __construct(
        public readonly int $claimed,
        public readonly int $sent,
        public readonly int $dropped,
        public readonly bool $failed,
    ) {
    }

    public static function nothing(): self
    {
        return new self(0, 0, 0, false);
    }

    public static function of(int $claimed, int $sent, int $dropped, bool $failed): self
    {
        return new self($claimed, $sent, $dropped, $failed);
    }

    public function isEmpty(): bool
    {
        return $this->claimed === 0;
    }
}
