<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\NormalizedHotel;

/**
 * End-to-end over the outbox: pull (Stage A) writes the link snapshot + the
 * outbox row atomically; the relay would publish it to RabbitMQ; here we
 * decode the outbox payload and run the handler (Stage B) directly.
 */
final class IngestSupplierTest extends IngestionFunctionalTestCase
{
    public function testPullWritesLinkAndOutboxAtomicallyThenHandlerWritesCanonical(): void
    {
        $source = new class implements CatalogSourceInterface {
            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage([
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
                ], null);
            }
        };

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // Stage A
        self::assertSame(1, $ingest->ingest('s1', $source));

        // Link snapshot + outbox row committed atomically by the pull.
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('outbox_messages'));

        $raw = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000007'",
        )->fetchOne();
        self::assertIsString($raw);
        self::assertStringContainsString('Hotel Seven', $raw);

        // Stage B: decode the outbox payload exactly as the relay's consumer would receive it.
        $payload = $this->entityManager->getConnection()->executeQuery(
            'SELECT payload, message_type FROM outbox_messages ORDER BY created_at ASC LIMIT 1',
        )->fetchAssociative();

        self::assertNotFalse($payload);
        self::assertSame(NormalizedHotelEvent::class, $payload['message_type']);

        $event = unserialize($payload['payload'], ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);

        /** @var NormalizedHotelEventHandler $handler */
        $handler = static::getContainer()->get(NormalizedHotelEventHandler::class);
        $handler($event);

        self::assertSame(1, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('ingestion_inbox'));

        $linkFk = $this->entityManager->getConnection()->executeQuery(
            "SELECT canonical_hotel_id FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000007'",
        )->fetchOne();
        self::assertNotFalse($linkFk);
        self::assertNotNull($linkFk);
    }

    public function testOversizedRawSnapshotIsReplacedByAMarkerButTheRecordSurvives(): void
    {
        $source = new class implements CatalogSourceInterface {
            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage([
                    new NormalizedHotel(
                        supplierCode: 's1',
                        supplierHotelId: 'S1-H-000008',
                        name: 'Blob Hotel',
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
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:08Z'),
                        rawPayload: ['supplier_hotel_id' => 'S1-H-000008', 'blob' => str_repeat('x', 300_000)],
                    ),
                ], null);
            }
        };

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // The record survives — the link row and the outbox event are written.
        self::assertSame(1, $ingest->ingest('s1', $source));
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('outbox_messages'));

        $raw = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload FROM supplier_hotel_links WHERE supplier_hotel_id = 'S1-H-000008'",
        )->fetchOne();

        // Valid JSON marker — not a broken truncated string.
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertTrue($decoded['_truncated']);
        self::assertGreaterThan(262_144, $decoded['_original_bytes']);
        self::assertArrayHasKey('_preview', $decoded);
        self::assertLessThanOrEqual(4_096, strlen($decoded['_preview']));
        self::assertArrayNotHasKey('blob', $decoded);
    }
}
