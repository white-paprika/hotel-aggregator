<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\Shared\Domain\Port\CounterInterface;
use Psr\Log\LoggerInterface;

/**
 * Emits the relay's per-drain metrics. Zero-delta metrics are skipped so idle
 * drains stay silent; a throwing counter backend is logged here and must never
 * masquerade as a drain failure.
 */
final class DrainMetrics
{
    public function __construct(
        private readonly CounterInterface $counter,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function report(DrainBatchResult $batch): void
    {
        try {
            foreach ([
                'published' => $batch->sent,
                'dropped' => $batch->dropped,
                'failed' => (int) $batch->failed,
                'reclaimed' => $batch->reclaimed,
            ] as $name => $delta) {
                if ($delta > 0) {
                    $this->counter->increment('ingestion.relay.' . $name, $delta);
                }
            }
        } catch (\Throwable $e) {
            $this->integrationLogger->error('Relay metrics emission failed', [
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
