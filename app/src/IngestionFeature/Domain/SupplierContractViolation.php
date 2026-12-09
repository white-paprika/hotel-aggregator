<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * A supplier contract violation found at the normalization point. Carries a
 * machine-readable reason from the shared rejection taxonomy (metric + log
 * dimension) and a human message.
 */
final class SupplierContractViolation
{
    public function __construct(
        public readonly RejectionReason $rejectionReason,
        public readonly string $message,
    ) {
    }
}
