<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * A supplier contract violation found at the normalization point. Carries a
 * machine-readable reason code (metric + log dimension) and a human message.
 */
final class ContractViolation
{
    public function __construct(
        public readonly string $reasonCode,
        public readonly string $message,
    ) {
    }
}
