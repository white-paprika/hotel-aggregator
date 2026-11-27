<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use App\IngestionFeature\Infrastructure\Messenger\OutboxRelay;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * The relay: claims pending rows (SKIP LOCKED), publishes to the sender, marks
 * published. Publish failures keep rows pending (rollback) for the next drain.
 */
final class OutboxRelayTest extends IngestionFunctionalTestCase
{
    public function testDrainPublishesAndMarksRows(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);
        $unitOfWork = static::getContainer()->get(UnitOfWorkInterface::class);

        $event = $this->event('S1-H-000009', '2026-01-01T00:10:03Z');
        $outbox->append(NormalizedHotelEvent::class, serialize($event));
        $outbox->append(NormalizedHotelEvent::class, serialize($event));

        $sent = [];
        $sender = new class($sent) implements SenderInterface {
            /** @param list<object> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };

        $relay = new OutboxRelay($unitOfWork, $outbox, $sender, new NullLogger());

        self::assertSame(2, $relay->drain(10));
        self::assertCount(2, $sent);
        self::assertInstanceOf(NormalizedHotelEvent::class, $sent[0]);
        self::assertSame('S1-H-000009', $sent[0]->supplierHotelId);
        self::assertSame(0, $this->pendingCount());
    }

    public function testDrainKeepsRowsPendingWhenSenderFails(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);
        $unitOfWork = static::getContainer()->get(UnitOfWorkInterface::class);

        $event = $this->event('S1-H-000010', '2026-01-01T00:10:03Z');
        $outbox->append(NormalizedHotelEvent::class, serialize($event));

        $sender = new class implements SenderInterface {
            public function send(Envelope $envelope): Envelope
            {
                throw new \RuntimeException('broker down');
            }
        };

        $relay = new OutboxRelay($unitOfWork, $outbox, $sender, new NullLogger());

        self::assertSame(0, $relay->drain(10));
        self::assertSame(1, $this->pendingCount());
    }

    public function testDrainDropsForeignClassPayloadsInsteadOfPoisoningTheQueue(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);
        $unitOfWork = static::getContainer()->get(UnitOfWorkInterface::class);

        // a serialized object of a DIFFERENT class: the allowed_classes
        // whitelist turns it into __PHP_Incomplete_Class, the instanceof guard
        // takes the drop path — the row is marked published, never re-claimed
        $outbox->append(\stdClass::class, serialize(new \stdClass()));

        $sent = [];
        $sender = new class($sent) implements SenderInterface {
            /** @param list<object> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };

        $relay = new OutboxRelay($unitOfWork, $outbox, $sender, new NullLogger());

        self::assertSame(1, $relay->drain(10));       // processed (dropped), not retried
        self::assertCount(0, $sent);                  // nothing was published
        self::assertSame(0, $this->pendingCount());   // marked published — no poison loop
    }

    private function pendingCount(): int
    {
        return (int) $this->entityManager->getConnection()->executeQuery(
            'SELECT COUNT(*) FROM outbox_messages WHERE published_at IS NULL',
        )->fetchOne();
    }
}
