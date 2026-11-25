<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

/**
 * Outcome of a canonical write. The terminal/transient classification is part
 * of the return type, not an exception taxonomy (R4): terminal outcomes are
 * returned as values (carrying the reason) and recorded + acked by the handler;
 * transient failures are NOT represented here — they still throw and are
 * retried by the transport's retry strategy.
 *
 * A Terminal result is produced only inside the writer's transform phase (R1),
 * before any write, so the "nothing half-written" guarantee is structural.
 */
final class CanonicalWriteResult
{
    private function __construct(
        public readonly WriteOutcome $outcome,
        public readonly ?string $reason,
    ) {
    }

    public static function succeeded(): self
    {
        return new self(WriteOutcome::Succeeded, null);
    }

    public static function terminal(string $reason): self
    {
        return new self(WriteOutcome::Terminal, $reason);
    }

    public function isTerminal(): bool
    {
        return $this->outcome === WriteOutcome::Terminal;
    }
}
