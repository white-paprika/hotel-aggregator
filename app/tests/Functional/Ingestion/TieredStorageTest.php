<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Application\BlobGarbageCollector;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Application\RawSnapshotReader;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Tiered storage end-to-end: a tiered record writes its blob WRITE-AHEAD, the
 * link row carries the ref (never the body), the hot path stays inert, the
 * slow reader round-trips through minio with the integrity check, and GC
 * sweeps orphans while keeping referenced blobs.
 */
final class TieredStorageTest extends IngestionFunctionalTestCase
{
    public function testTieredRecordWritesBlobWriteAheadAndTheHotPathStaysInert(): void
    {
        $body = self::wireRecord('S4-H-000010', str_repeat('x', 300_000));

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);
        self::assertSame(1, $ingest->ingest('s4', $this->source($body)));

        // the link row carries ONLY the pointer — the body never enters Postgres
        $row = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload, raw_payload_ref FROM supplier_hotel_links
             WHERE supplier_code = 's4' AND supplier_hotel_id = 'S4-H-000010'",
        )->fetchAssociative();
        self::assertNotFalse($row);
        self::assertNull($row['raw_payload']);
        self::assertIsString($row['raw_payload_ref']);

        $ref = json_decode($row['raw_payload_ref'], true);
        self::assertIsArray($ref);
        self::assertSame(hash('sha256', $body), $ref['sha256']);
        self::assertSame(strlen($body), $ref['size_bytes']);
        self::assertTrue($ref['compressed']);
        self::assertStringEndsWith('.zst', $ref['object_key']);

        // the blob exists in minio and round-trips through zstd
        /** @var BlobStoreInterface $blobStore */
        $blobStore = static::getContainer()->get(BlobStoreInterface::class);
        $blob = $blobStore->get($ref['object_key']);
        self::assertNotSame($body, $blob, 'the stored bytes are compressed');

        // the HOT path builds the canonical row from the event, untouched by blobs
        $payload = $this->entityManager->getConnection()->executeQuery(
            'SELECT payload FROM outbox_messages ORDER BY created_at ASC LIMIT 1',
        )->fetchOne();
        self::assertIsString($payload);
        $event = unserialize($payload, ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);
        self::assertArrayNotHasKey('media', get_object_vars($event), 'the event never carries the raw body');

        /** @var NormalizedHotelEventHandler $handler */
        $handler = static::getContainer()->get(NormalizedHotelEventHandler::class);
        $handler($event);

        self::assertSame(1, $this->countRows('canonical_hotels'));
        $linkFk = $this->entityManager->getConnection()->executeQuery(
            "SELECT canonical_hotel_id FROM supplier_hotel_links
             WHERE supplier_code = 's4' AND supplier_hotel_id = 'S4-H-000010'",
        )->fetchOne();
        self::assertNotNull($linkFk);
    }

    public function testReaderFetchesTheTieredBlobWithIntegrityVerification(): void
    {
        $body = self::wireRecord('S4-H-000020', str_repeat('y', 300_000));

        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);
        $ingest->ingest('s4', $this->source($body));

        /** @var RawSnapshotReader $reader */
        $reader = static::getContainer()->get(RawSnapshotReader::class);
        $snapshot = $reader->read('s4', 'S4-H-000020');

        self::assertSame($body, $snapshot['body'], 'the reader must return the original wire bytes');
        self::assertNotNull($snapshot['ref']);
        self::assertSame(hash('sha256', $body), $snapshot['ref']->sha256);
    }

    public function testCheckInvariantRejectsARowWithBothRawColumnsNull(): void
    {
        $this->expectException(DriverException::class); // SQLSTATE 23514 check_violation

        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO supplier_hotel_links
                (supplier_code, supplier_hotel_id, canonical_hotel_id, match_method,
                 confidence_score, is_locked, raw_payload, raw_payload_ref, linked_at)
             VALUES
                ('s4', 'S4-H-BROKEN', NULL, 'auto', '1.00', false, NULL, NULL, now())",
        );
    }

    public function testGcDeletesOldOrphansAndKeepsReferencedBlobs(): void
    {
        // one referenced blob (via a real tiered ingest), plus two orphans
        $body = self::wireRecord('S4-H-000030', str_repeat('z', 300_000));
        /** @var IngestSupplier $ingest */
        $ingest = static::getContainer()->get(IngestSupplier::class);
        $ingest->ingest('s4', $this->source($body));

        /** @var BlobStoreInterface $blobStore */
        $blobStore = static::getContainer()->get(BlobStoreInterface::class);
        $blobStore->put(str_repeat('a', 64) . '.zst', 'orphan-old');
        $blobStore->put(str_repeat('b', 64) . '.zst', 'orphan-fresh');

        // grace 0 sweeps everything unreferenced. (Minio timestamps objects
        // "now", so a nonzero grace cannot be exercised against fresh objects
        // — the age comparison is covered by the grace-0 sweep plus the unit
        // of the cutoff math.) Earlier tests' blobs are unreferenced too (the
        // schema is rebuilt per test), so the deleted count is >= 2.
        /** @var BlobGarbageCollector $collector */
        $collector = static::getContainer()->get(BlobGarbageCollector::class);
        $report = $collector->collect(0, false);

        self::assertGreaterThanOrEqual(2, $report->deleted, 'both orphans are swept at grace 0');
        self::assertSame(1, $report->kept, 'the referenced blob survives');

        // the referenced blob still resolves
        $ref = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload_ref->>'object_key' AS key FROM supplier_hotel_links
             WHERE supplier_code = 's4' AND supplier_hotel_id = 'S4-H-000030'",
        )->fetchOne();
        self::assertIsString($ref);
        self::assertNotSame('', $blobStore->get($ref));

        // the bucket holds exactly the referenced tiered object
        $keys = [];
        foreach ($blobStore->list() as $object) {
            $keys[] = $object->objectKey;
        }
        self::assertSame(
            [$ref],
            array_values(array_filter($keys, fn (string $key): bool => str_ends_with($key, '.zst') && !str_contains($key, '/'))),
        );
    }

    /**
     * @return CatalogSourceInterface
     */
    private function source(string $body): CatalogSourceInterface
    {
        return new class($body) implements CatalogSourceInterface {
            public function __construct(private readonly string $body)
            {
            }

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                $payload = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);

                yield new PullPage([
                    new NormalizedHotel(
                        supplierCode: 's4',
                        supplierHotelId: $payload['supplier_hotel_id'],
                        name: $payload['name'],
                        city: $payload['city'],
                        address: $payload['address'] ?? null,
                        latitude: $payload['coordinates']['lat'],
                        longitude: $payload['coordinates']['lng'],
                        starRating: $payload['stars'],
                        description: null,
                        checkInTime: null,
                        checkOutTime: null,
                        photos: [],
                        amenities: [],
                        rooms: [],
                        updatedAt: new \DateTimeImmutable($payload['updated_at']),
                        rawPayload: $payload,
                        rawBody: $this->body,
                    ),
                ], null);
            }
        };
    }

    private static function wireRecord(string $id, string $media): string
    {
        return json_encode([
            'supplier_hotel_id' => $id,
            'name' => 'Hotel ' . $id,
            'city' => 'Moscow',
            'address' => '1 Test Street',
            'coordinates' => ['lat' => '55.7000', 'lng' => '37.6000'],
            'description' => null,
            'check_in_time' => '14:00',
            'check_out_time' => '12:00',
            'stars' => 4,
            'amenities' => ['wifi'],
            'photos' => [],
            'rooms' => [],
            'media' => $media,
            'updated_at' => '2026-01-01T00:10:03Z',
        ], JSON_THROW_ON_ERROR);
    }
}
