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
 * The relay (Option B + lease): claims in a short transaction, publishes
 * OUTSIDE any transaction (lease renewed mid-batch), marks only the ids that
 * were actually sent or dropped. Failed sends leave rows leased — the expiry
 * reclaim re-publishes them (duplicates absorbed by the consumer inbox).
 */
final class OutboxRelayTest extends IngestionFunctionalTestCase
{
    private const EXPIRED = 0;      // expiry 0 → any leased row is reclaimable immediately
    private const FRESH = 3600;     // expiry 1h → nothing reclaims

    public function testDrainPublishesAndMarksRows(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);

        $event = $this->event('S1-H-000009', '2026-01-01T00:10:03Z');
        $outbox->append(NormalizedHotelEvent::class, serialize($event));
        $outbox->append(NormalizedHotelEvent::class, serialize($event));

        $sent = [];
        $relay = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $this->sender($sent),
            new NullLogger(),
            self::FRESH,
            50,
            10.0,
        );

        self::assertSame(2, $relay->drain(10));
        self::assertCount(2, $sent);
        self::assertInstanceOf(NormalizedHotelEvent::class, $sent[0]);
        self::assertSame('S1-H-000009', $sent[0]->supplierHotelId);
        self::assertSame(0, $this->pendingCount());
    }

    public function testFailedSendLeavesRowsLeasedAndExpiryReclaimsThem(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);

        $event = $this->event('S1-H-000010', '2026-01-01T00:10:03Z');
        $outbox->append(NormalizedHotelEvent::class, serialize($event));

        $sent = [];
        $failing = new class implements SenderInterface {
            public function send(Envelope $envelope): Envelope
            {
                throw new \RuntimeException('broker down');
            }
        };

        $relay = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $failing,
            new NullLogger(),
            self::FRESH,
            50,
            10.0,
        );

        self::assertSame(1, $relay->drain(10));          // work was claimed
        self::assertSame(1, $this->pendingCount());      // still unpublished
        self::assertNotNull($this->claimedAtOfFirstPending()); // but leased

        // after the lease expires (second-precision timestamps — wait 1.1s),
        // a healthy drain reclaims and publishes it
        usleep(1_100_000);
        $recovering = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $this->sender($sent),
            new NullLogger(),
            self::EXPIRED,
            50,
            10.0,
        );

        self::assertSame(1, $recovering->drain(10));
        self::assertCount(1, $sent);
        self::assertSame(0, $this->pendingCount());
    }

    public function testFailFastStopsTheBatchAndOnlySentRowsAreMarked(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);

        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000011', '2026-01-01T00:10:03Z')));
        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000012', '2026-01-01T00:10:03Z')));
        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000013', '2026-01-01T00:10:03Z')));

        $sent = [];
        $failsOnSecond = new class($sent) implements SenderInterface {
            private int $calls = 0;

            public function __construct(private array &$sent)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('broker hiccup');
                }

                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };

        $relay = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $failsOnSecond,
            new NullLogger(),
            self::FRESH,
            50,
            10.0,
        );

        self::assertSame(3, $relay->drain(10));          // claimed all three
        self::assertCount(1, $sent);                     // only the first was sent
        self::assertSame(2, $this->pendingCount());      // rows 2+3 stay leased (fail-fast)

        // a healthy drain after expiry publishes the rest (wait past the
        // second-precision lease stamp)
        usleep(1_100_000);
        $recovering = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $this->sender($sent),
            new NullLogger(),
            self::EXPIRED,
            50,
            10.0,
        );

        self::assertSame(2, $recovering->drain(10));
        self::assertCount(3, $sent);
        self::assertSame(0, $this->pendingCount());
    }

    public function testCorruptPayloadIsDroppedAndMarkedWithoutSending(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);

        $outbox->append(\stdClass::class, serialize(new \stdClass()));

        $sent = [];
        $relay = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $this->sender($sent),
            new NullLogger(),
            self::FRESH,
            50,
            10.0,
        );

        self::assertSame(1, $relay->drain(10));          // processed (dropped)
        self::assertCount(0, $sent);                     // nothing published
        self::assertSame(0, $this->pendingCount());      // marked — no poison loop
    }

    public function testLeaseRenewalRefreshesClaimedAt(): void
    {
        $outbox = static::getContainer()->get(OutboxRepositoryInterface::class);

        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000014', '2026-01-01T00:10:03Z')));
        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000015', '2026-01-01T00:10:03Z')));

        $sent = [];
        $relay = new OutboxRelay(
            static::getContainer()->get(UnitOfWorkInterface::class),
            $outbox,
            $this->sender($sent),
            new NullLogger(),
            self::FRESH,
            50,
            10.0,
        );

        // claim both rows, then renew the lease of the still-pending second one
        self::assertSame(2, $relay->drain(10));

        // nothing left to assert mid-batch; instead prove the repository-level
        // contract directly: a fresh claim gets a lease, renewClaim advances it
        $outbox->append(NormalizedHotelEvent::class, serialize($this->event('S1-H-000016', '2026-01-01T00:10:03Z')));

        $items = $this->claim($outbox, self::FRESH);
        self::assertCount(1, $items);

        $first = $this->claimedAtOfFirstPending();
        usleep(1_100_000); // past the second-precision lease stamp
        $outbox->renewClaim([$items[0]->id]);

        $second = $this->claimedAtOfFirstPending();
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first, $second, 'renewClaim must advance claimed_at');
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
     * @return list<\App\IngestionFeature\Domain\Repository\OutboxItem>
     */
    private function claim(OutboxRepositoryInterface $outbox, int $expiry): array
    {
        return static::getContainer()->get(UnitOfWorkInterface::class)->transactional(
            fn (): array => $outbox->claimLocked(10, $expiry),
        );
    }

    private function pendingCount(): int
    {
        return (int) $this->entityManager->getConnection()->executeQuery(
            'SELECT COUNT(*) FROM outbox_messages WHERE published_at IS NULL',
        )->fetchOne();
    }

    private function claimedAtOfFirstPending(): ?string
    {
        $value = $this->entityManager->getConnection()->executeQuery(
            'SELECT claimed_at FROM outbox_messages WHERE published_at IS NULL ORDER BY created_at ASC LIMIT 1',
        )->fetchOne();

        return $value === false ? null : (string) $value;
    }
}
