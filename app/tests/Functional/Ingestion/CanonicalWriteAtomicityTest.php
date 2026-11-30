<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The write unit owns its transaction (Option B — explicit UnitOfWork port):
 * when any write fails mid-writer, the inbox row and the canonical rows roll
 * back together. (Found during the RabbitMQ cleanup: with the old middleware
 * design the atomicity silently vanished if a handler was called outside the
 * bus — now it is part of the writer's code.)
 *
 * The failure trigger is a genuine DB-level error (invalid UTF-8 inside the
 * photos JSONB) — a transient failure that validation cannot classify — so the
 * handler throws, the writer's transaction rolls back, and the transport
 * would retry.
 */
final class CanonicalWriteAtomicityTest extends IngestionFunctionalTestCase
{
    public function testHandlerRunsInOneTransaction(): void
    {
        /** @var MessageBusInterface $bus */
        $bus = static::getContainer()->get(MessageBusInterface::class);

        // the pull writes the link first (D2: the writer requires it)
        $this->seedLink('S1-H-ATOMIC');

        // invalid UTF-8 inside photos: the canonical INSERT fails AFTER the
        // inbox gate insert, so both must roll back together.
        $event = new NormalizedHotelEvent(
            messageId: '01a10000-0000-7000-8000-000000000000',
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: 'S1-H-ATOMIC',
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            name: 'Test Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: 4,
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: ["\xC3\x28"],
        );

        try {
            $bus->dispatch($event);
            self::fail('Expected the canonical write to fail');
        } catch (\Throwable) {
            // the handler failed mid-transaction
        }

        // All partial writes were rolled back — none survived the failure.
        // (the seeded link row was committed before the handler transaction)
        self::assertSame(0, $this->countRows('ingestion_inbox'));
        self::assertSame(0, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(0, $this->countRows('ingestion_failures'));
    }
}
