<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\DrainMetrics;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxMessagePublisher;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxPayloadDecoder;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxRelay;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * The drain() → DrainResult mapping layer, unit-tested without Postgres: a
 * failed batch becomes failure(reason) + a log line; a successful batch maps
 * the tallies verbatim.
 */
final class OutboxRelayTest extends TestCase
{
    public function testFailedBatchMapsToFailureResultAndLogs(): void
    {
        $outbox = new class implements OutboxRepositoryInterface {
            public function append(string $messageType, string $payload): string
            {
                return 'id';
            }

            public function appendMany(string $messageType, array $payloads): void
            {
            }

            public function claimLocked(int $limit, int $claimExpirySeconds): ClaimedBatch
            {
                throw new \RuntimeException('connection refused');
            }

            public function markPublished(array $ids): int
            {
                return 0;
            }

            public function renewClaim(array $ids): void
            {
            }
        };

        $logger = $this->logger();
        $relay = $this->relay($outbox, $this->sender(), $this->counter(), $logger);

        $result = $relay->drain(10);

        self::assertTrue($result->failed);
        self::assertSame(0, $result->claimed);
        self::assertStringContainsString('claim: connection refused', $result->failureReason);
        self::assertNotEmpty($logger->records);
        self::assertStringContainsString('Relay drain failed', $logger->records[0][1]);
    }

    public function testSuccessfulBatchMapsTheTallies(): void
    {
        $outbox = new class implements OutboxRepositoryInterface {
            /** @var list<string> */
            public array $marked = [];

            public function append(string $messageType, string $payload): string
            {
                return 'id';
            }

            public function appendMany(string $messageType, array $payloads): void
            {
            }

            public function claimLocked(int $limit, int $claimExpirySeconds): ClaimedBatch
            {
                return new ClaimedBatch([new OutboxItem('id-1', serialize($this->event()))], 0);
            }

            public function markPublished(array $ids): int
            {
                $this->marked = $ids;

                return count($ids);
            }

            public function renewClaim(array $ids): void
            {
            }

            private function event(): NormalizedHotelEvent
            {
                return new NormalizedHotelEvent(
                    messageId: '01a00000-0000-7000-8000-000000000000',
                    schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
                    supplierCode: 's1',
                    supplierHotelId: 'S1-H-000042',
                    updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                    name: 'Hotel',
                    city: 'Moscow',
                    address: null,
                    latitude: '55.7',
                    longitude: '37.6',
                    starRating: 4,
                    description: null,
                    checkInTime: null,
                    checkOutTime: null,
                    photos: [],
                );
            }
        };

        $sent = [];
        $relay = $this->relay($outbox, $this->sender($sent), $this->counter(), $this->logger());

        $result = $relay->drain(10);

        self::assertFalse($result->failed);
        self::assertSame(1, $result->claimed);
        self::assertSame(1, $result->sent);
        self::assertSame(0, $result->dropped);
        self::assertNull($result->failureReason);
        self::assertCount(1, $sent);
        self::assertSame(['id-1'], $outbox->marked);
    }

    private function relay(
        OutboxRepositoryInterface $outbox,
        SenderInterface $sender,
        CounterInterface $counter,
        LoggerInterface $logger,
    ): OutboxRelay {
        return new OutboxRelay(
            new class implements UnitOfWorkInterface {
                public function transactional(callable $operation): mixed
                {
                    return $operation();
                }
            },
            $outbox,
            new OutboxMessagePublisher(new OutboxPayloadDecoder(1_048_576), $sender, $logger),
            new DrainMetrics($counter, $logger),
            $logger,
            30,
            10.0,
        );
    }

    /**
     * @param list<object> $sent
     */
    private function sender(array &$sent = []): SenderInterface
    {
        return new class($sent) implements SenderInterface {
            public function __construct(private array &$sent)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };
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
