<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\IngestionFeature\Infrastructure\Messenger\Outbox\DrainBatchResult;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\DrainMetrics;
use App\Shared\Domain\Port\CounterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

final class DrainMetricsTest extends TestCase
{
    public function testEmitsOnlyNonZeroDeltas(): void
    {
        $counter = $this->counter();
        $metrics = new DrainMetrics($counter, $this->logger());

        $metrics->report(DrainBatchResult::success(claimed: 3, reclaimed: 1, sent: 2, dropped: 1, failed: false));

        self::assertSame(2, $counter->metrics['ingestion.relay.published']);
        self::assertSame(1, $counter->metrics['ingestion.relay.dropped']);
        self::assertSame(1, $counter->metrics['ingestion.relay.reclaimed']);
        self::assertArrayNotHasKey('ingestion.relay.failed', $counter->metrics);
    }

    public function testFailedBatchEmitsFailedMetric(): void
    {
        $counter = $this->counter();
        $metrics = new DrainMetrics($counter, $this->logger());

        $metrics->report(DrainBatchResult::success(claimed: 3, reclaimed: 0, sent: 1, dropped: 0, failed: true));

        self::assertSame(1, $counter->metrics['ingestion.relay.failed']);
    }

    public function testThrowingCounterIsLoggedNotThrown(): void
    {
        $logger = $this->logger();
        $throwing = new class implements CounterInterface {
            public function increment(string $metric, int $delta = 1): void
            {
                throw new \RuntimeException('statsd down');
            }
        };

        (new DrainMetrics($throwing, $logger))->report(DrainBatchResult::success(3, 0, 3, 0, false));

        self::assertNotEmpty($logger->records);
        self::assertStringContainsString('Relay metrics emission failed', $logger->records[0][1]);
    }

    /**
     * @return CounterInterface&object{metrics: array<string, int>}
     */
    private function counter(): CounterInterface
    {
        return new class implements CounterInterface {
            /** @var array<string, int> */
            public array $metrics = [];

            public function increment(string $metric, int $delta = 1): void
            {
                $this->metrics[$metric] = ($this->metrics[$metric] ?? 0) + $delta;
            }
        };
    }

    /**
     * @return LoggerInterface&object{records: list<array{0: mixed, 1: string}>}
     */
    private function logger(): LoggerInterface
    {
        return new class extends AbstractLogger {
            /** @var list<array{0: mixed, 1: string}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, $message];
            }
        };
    }
}
