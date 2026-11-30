<?php

declare(strict_types=1);

namespace App\Shared\Domain\Port;

/**
 * The aggregated /health report: overall health (all critical checks passed)
 * plus the per-check entries in the payload's wire shape.
 */
final class HealthReport
{
    /**
     * @param list<array{name: string, status: string, detail: ?string}> $checks
     */
    public function __construct(
        public readonly bool $healthy,
        public readonly array $checks,
    ) {
    }
}
