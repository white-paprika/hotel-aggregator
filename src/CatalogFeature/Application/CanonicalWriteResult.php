<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Exception\TerminalReason;

/**
 * Outcome of a canonical write. The classification is part of the return
 * type, not an exception taxonomy: terminal outcomes are returned as values
 * (carrying the machine-readable kind + the reason) and recorded + acked by
 * the handler; transient failures are NOT represented here — they still throw
 * and are retried by the transport's retry strategy.
 *
 * A Terminal result is produced only before any write, so the "nothing
 * half-written" guarantee is structural. Duplicate means the dedupe gate was
 * already consumed — the final outcome for this message already exists and
 * the handler must do nothing (not even a resolved-marking UPDATE).
 */
final class CanonicalWriteResult
{
    private function __construct(
        public readonly WriteOutcome $outcome,
        public readonly ?TerminalReason $kind,
        public readonly ?string $reason,
    ) {
    }

    public static function succeeded(): self
    {
        return new self(WriteOutcome::Succeeded, null, null);
    }

    public static function duplicate(): self
    {
        return new self(WriteOutcome::Duplicate, null, null);
    }

    public static function terminal(TerminalReason $kind, string $reason): self
    {
        return new self(WriteOutcome::Terminal, $kind, $reason);
    }

    public function isTerminal(): bool
    {
        return $this->outcome === WriteOutcome::Terminal;
    }
}
