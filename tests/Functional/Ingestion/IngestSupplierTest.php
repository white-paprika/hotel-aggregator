<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\NormalizedHotel;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * End-to-end: pull (Stage A) enqueues link snapshots + events atomically, the
 * handler (Stage B) drains them into the canonical model.
 */
final class IngestSupplierTest extends IngestionFunctionalTestCase
{
    public function testPullEnqueuesAndHandlerWritesCanonical(): void
    {
        $source = new class implements CatalogSourceInterface {
            public function pull(): iterable
            {
                yield [
                    new NormalizedHotel(
                        supplierCode: 's1',
                        supplierHotelId: 'S1-H-000007',
                        name: 'Hotel Seven',
                        city: 'Moscow',
                        address: '7 Seven Street',
                        latitude: '55.7',
                        longitude: '37.6',
                        starRating: 4,
                        description: null,
                        checkInTime: '14:00',
                        checkOutTime: '12:00',
                        photos: [],
                        amenities: [],
                        rooms: [['room_type_name' => 'Standard Double', 'capacity' => 2]],
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:07Z'),
                        rawPayload: ['supplier_hotel_id' => 'S1-H-000007', 'name' => 'Hotel Seven'],
                    ),
                ];
            }
        };

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // Stage A
        self::assertSame(1, $ingest->ingest('s1', $source));

        // Link snapshot + queue row committed atomically by the pull.
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('messenger_messages'));

        $raw = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000007'",
        )->fetchOne();
        self::assertIsString($raw);
        self::assertStringContainsString('Hotel Seven', $raw);

        // Stage B: drain the queue through the real handler.
        /** @var ReceiverInterface $transport */
        $transport = static::getContainer()->get('messenger.transport.ingestion');
        /** @var NormalizedHotelEventHandler $handler */
        $handler = static::getContainer()->get(NormalizedHotelEventHandler::class);

        $handled = 0;
        foreach ($transport->get() as $envelope) {
            $handler($envelope->getMessage());
            $transport->ack($envelope);
            ++$handled;
        }

        self::assertSame(1, $handled);
        self::assertSame(1, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('ingestion_inbox'));

        $link = $this->entityManager->getConnection()->executeQuery(
            "SELECT canonical_hotel_id FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000007'",
        )->fetchOne();
        self::assertNotFalse($link);
        self::assertNotNull($link);
    }
}
