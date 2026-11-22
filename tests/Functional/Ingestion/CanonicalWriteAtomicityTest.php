<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The doctrine_transaction middleware makes the canonical write atomic: when
 * any write fails mid-handler, the inbox row and the canonical rows roll back
 * together. (Found during the RabbitMQ cleanup: the middleware was never wired
 * into the bus, so every raw-SQL statement used to auto-commit individually.)
 */
final class CanonicalWriteAtomicityTest extends IngestionFunctionalTestCase
{
    public function testHandlerRunsInOneTransaction(): void
    {
        /** @var MessageBusInterface $bus */
        $bus = static::getContainer()->get(MessageBusInterface::class);

        // supplier_hotel_id exceeds VARCHAR(64): the link upsert in the onboard
        // branch fails AFTER the inbox insert and the canonical insert.
        $event = new NormalizedHotelEvent(
            messageId: '01a10000-0000-7000-8000-000000000000',
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: str_repeat('x', 100),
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
            photos: [],
            amenities: [],
            rooms: [],
        );

        try {
            $bus->dispatch($event);
            self::fail('Expected the link write to fail');
        } catch (\Throwable) {
            // the handler failed mid-transaction
        }

        // All partial writes were rolled back — none survived the failure.
        self::assertSame(0, $this->countRows('ingestion_inbox'));
        self::assertSame(0, $this->countRows('canonical_hotels'));
        self::assertSame(0, $this->countRows('supplier_hotel_links'));
        self::assertSame(0, $this->countRows('ingestion_failures'));
    }
}
