<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\Domain\Exception\TerminalReason;

/**
 * A violation of the event contract. Deliberately NOT a CanonicalWriteResult:
 * a validator can never produce a "success", so the type cannot be mistaken
 * for one; the writer converts it into a terminal outcome.
 */
final class EventContractViolation
{
    public function __construct(
        public readonly TerminalReason $kind,
        public readonly string $reason,
    ) {
    }
}
