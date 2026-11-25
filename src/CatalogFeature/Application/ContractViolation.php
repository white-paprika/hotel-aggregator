<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Exception\TerminalReason;

/**
 * A violation of the event contract, produced by the write() gates. Deliberately
 * NOT a CanonicalWriteResult: the gates only detect the violation, and the
 * writer decides how to convert it into an outcome — a gate can never produce
 * a "success", so the type cannot be mistaken for one.
 */
final class ContractViolation
{
    public function __construct(
        public readonly TerminalReason $kind,
        public readonly string $reason,
    ) {
    }
}
