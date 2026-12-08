<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;

/**
 * End-to-end over the outbox: the pull writes the link snapshot + the
 * outbox row atomically; the relay would publish it to RabbitMQ; here we
 * decode the outbox payload and run the handler directly.
 */
final class IngestSupplierTest extends IngestionFunctionalTestCase
{
    public function testPullWritesLinkAndOutboxAtomicallyThenHandlerWritesCanonical(): void
    {
        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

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
                        rawBody: '{"supplier_hotel_id":"S1-H-000007","name":"Hotel Seven"}',
                    ),
                ], null);
            }
        };

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // Pull.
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

        // Handle: decode the outbox payload exactly as the relay's consumer would receive it.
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

    public function testOversizedRecordIsRejectedWholeIntoQuarantine(): void
    {
        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // nothing of the violating record is ingested — no link, no outbox
        self::assertSame(0, $ingest->ingest('s1', $this->violatingSource('s1')));
        self::assertSame(0, $this->countRows('supplier_hotel_links'));
        self::assertSame(0, $this->countRows('outbox_messages'));

        // the quarantine index row exists with the reason
        $row = $this->entityManager->getConnection()->executeQuery(
            "SELECT reason_code, object_key, size_bytes, sha256 FROM raw_quarantine
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000008'",
        )->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame('record_too_large', $row['reason_code']);
        self::assertGreaterThan(262_144, (int) $row['size_bytes']);
        self::assertStringContainsString('s1/', (string) $row['object_key']);
        self::assertSame(64, strlen((string) $row['sha256']));

        // and the full body was preserved as an object in minio
        $client = new \AsyncAws\SimpleS3\SimpleS3Client([
            'endpoint' => 'http://minio:9000',
            'accessKeyId' => 'minioadmin',
            'accessKeySecret' => 'minioadmin',
            'region' => 'us-east-1',
            'pathStyleEndpoint' => 'true',
        ]);
        $body = (string) $client->download('ingestion-quarantine', (string) $row['object_key']);
        self::assertStringContainsString('S1-H-000008', $body);
        self::assertStringContainsString(str_repeat('x', 100), $body);
    }

    public function testReQuarantiningTheSameRecordIsIdempotentAndCrossSupplierBodiesKeepTheirOwnRows(): void
    {
        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        // first rejection creates the row
        self::assertSame(0, $ingest->ingest('s1', $this->violatingSource('s1')));
        self::assertSame(1, $this->countRows('raw_quarantine'));

        // a page-transaction retry re-encounters the SAME violating record —
        // the widened unique key makes the re-quarantine a no-op, not a crash
        self::assertSame(0, $ingest->ingest('s1', $this->violatingSource('s1')));
        self::assertSame(1, $this->countRows('raw_quarantine'));

        // a byte-identical body from ANOTHER supplier keeps its own row
        self::assertSame(0, $ingest->ingest('s2', $this->violatingSource('s2')));
        self::assertSame(2, $this->countRows('raw_quarantine'));

        $rows = $this->entityManager->getConnection()->executeQuery(
            "SELECT supplier_code, object_key FROM raw_quarantine ORDER BY supplier_code",
        )->fetchAllAssociative();
        self::assertCount(2, $rows);
        self::assertSame(['s1', 's2'], array_column($rows, 'supplier_code'));
        self::assertStringContainsString('s1/', (string) $rows[0]['object_key']);
        self::assertStringContainsString('s2/', (string) $rows[1]['object_key']);
    }

    public function testAdapterLevelRejectIsQuarantinedWithADerivedIdAndTheCursorAdvances(): void
    {
        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage(
                    hotels: [
                        new NormalizedHotel(
                            supplierCode: 's1',
                            supplierHotelId: 'S1-H-000009',
                            name: 'Hotel Nine',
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
                            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:09Z'),
                            rawPayload: ['supplier_hotel_id' => 'S1-H-000009', 'name' => 'Hotel Nine'],
                            rawBody: '{"supplier_hotel_id":"S1-H-000009","name":"Hotel Nine"}',
                        ),
                    ],
                    nextCursor: 'frontier-1',
                    rejected: [
                        new RejectedRecord('s1', null, RejectionReason::MalformedJson, 'not JSON', 'garbage-line'),
                    ],
                );
            }
        };

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);

        self::assertSame(1, $ingest->ingest('s1', $source));

        // the reject is quarantined with a deterministic derived identity
        $row = $this->entityManager->getConnection()->executeQuery(
            "SELECT supplier_hotel_id, reason_code, object_key FROM raw_quarantine WHERE supplier_code = 's1'",
        )->fetchAssociative();
        self::assertNotFalse($row);
        self::assertSame('unparseable:' . substr(hash('sha256', 'garbage-line'), 0, 16), $row['supplier_hotel_id']);
        self::assertSame('malformed_json', $row['reason_code']);
        self::assertStringContainsString('s1/', (string) $row['object_key']);

        // the verbatim body is preserved in minio
        $client = new \AsyncAws\SimpleS3\SimpleS3Client([
            'endpoint' => 'http://minio:9000',
            'accessKeyId' => 'minioadmin',
            'accessKeySecret' => 'minioadmin',
            'region' => 'us-east-1',
            'pathStyleEndpoint' => 'true',
        ]);
        $body = (string) $client->download('ingestion-quarantine', (string) $row['object_key']);
        self::assertSame('garbage-line', $body);

        // the valid record still flows, and the frontier advanced past the reject
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('outbox_messages'));

        /** @var SupplierPullCursorStoreInterface $cursorStore */
        $cursorStore = static::getContainer()->get(SupplierPullCursorStoreInterface::class);
        self::assertSame('frontier-1', $cursorStore->get('s1'));
    }

    private function violatingSource(string $supplierCode): CatalogSourceInterface
    {
        return new class($supplierCode) implements CatalogSourceInterface {
            public function __construct(private readonly string $supplierCode)
            {
            }

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                $rawBody = json_encode(['supplier_hotel_id' => 'S1-H-000008', 'blob' => str_repeat('x', 300_000)], JSON_THROW_ON_ERROR);

                yield new PullPage([
                    new NormalizedHotel(
                        supplierCode: $this->supplierCode,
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
                        rawBody: $rawBody,
                    ),
                ], null);
            }
        };
    }
}