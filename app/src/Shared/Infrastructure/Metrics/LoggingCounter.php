<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Metrics;

use App\Shared\Domain\Port\CounterInterface;
use Psr\Log\LoggerInterface;

/**
 * Emits each counter increment as a structured log line on the integration
 * channel, keyed by `metric`. Ops aggregate these into real counters/dashboards
 * — the port stays the seam if a statsd/cache backend replaces this later.
 */
final class LoggingCounter implements CounterInterface
{
    public function __construct(private readonly LoggerInterface $integrationLogger)
    {
    }

    public function increment(string $metric, int $delta = 1): void
    {
        $this->integrationLogger->info('metric', [
            'metric' => $metric,
            'delta' => $delta,
        ]);
    }
}
