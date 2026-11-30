<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Exception\TerminalReason;

/**
 * Outcome of a canonical write. Terminal outcomes are values (kind + reason),
 * transient failures are NOT represented here — they throw and are retried by
 * the transport. A Terminal result is produced only before any write.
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

    /**
     * The TerminalReason of a terminal result. Throws on non-terminal results:
     * the outcome and the kind are constructed together, so reaching this on a
     * non-terminal result is a programmer error, not a data condition.
     */
    public function terminalKind(): TerminalReason
    {
        if ($this->kind === null) {
            throw new \LogicException('A non-terminal result carries no TerminalReason.');
        }

        return $this->kind;
    }
}
