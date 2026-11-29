<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxMessagePublisher;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\OutboxPayloadDecoder;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\PublishOutcome;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final class OutboxMessagePublisherTest extends TestCase
{
    public function testValidEventIsSent(): void
    {
        $sent = [];
        $publisher = new OutboxMessagePublisher(
            new OutboxPayloadDecoder(1_048_576),
            $this->sender($sent),
            $this->logger(),
        );

        $outcome = $publisher->publish(new OutboxItem('id-1', serialize($this->event())));

        self::assertSame(PublishOutcome::Sent, $outcome);
        self::assertCount(1, $sent);
        self::assertInstanceOf(NormalizedHotelEvent::class, $sent[0]);
    }

    public function testCorruptPayloadIsDroppedWithLogWithoutSending(): void
    {
        $sent = [];
        $logger = $this->logger();
        $publisher = new OutboxMessagePublisher(new OutboxPayloadDecoder(1_048_576), $this->sender($sent), $logger);

        $outcome = $publisher->publish(new OutboxItem('id-2', serialize(new \stdClass())));

        self::assertSame(PublishOutcome::Dropped, $outcome);
        self::assertCount(0, $sent);
        self::assertNotEmpty($logger->records);
        self::assertStringContainsString('Outbox payload dropped', $logger->records[0][1]);
    }

    public function testSendFailureIsFailedWithLog(): void
    {
        $failing = new class implements SenderInterface {
            public function send(Envelope $envelope): Envelope
            {
                throw new \RuntimeException('broker down');
            }
        };
        $logger = $this->logger();
        $publisher = new OutboxMessagePublisher(new OutboxPayloadDecoder(1_048_576), $failing, $logger);

        $outcome = $publisher->publish(new OutboxItem('id-3', serialize($this->event())));

        self::assertSame(PublishOutcome::Failed, $outcome);
        self::assertNotEmpty($logger->records);
        self::assertStringContainsString('row stays claimed', $logger->records[0][1]);
    }

    /**
     * @param list<object> $sent
     */
    private function sender(array &$sent): SenderInterface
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
}
