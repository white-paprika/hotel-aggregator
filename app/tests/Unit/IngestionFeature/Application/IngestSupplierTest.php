<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\ContractValidator;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\QuarantinedRecord;
use App\IngestionFeature\Domain\RejectionReason;
use App\IngestionFeature\Domain\RejectedRecord;
use App\IngestionFeature\Domain\Repository\BlobObject;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use App\IngestionFeature\Domain\Repository\CompressorInterface;
use App\IngestionFeature\Domain\Repository\QuarantineStoreInterface;
use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
use App\IngestionFeature\Domain\SnapshotTierPolicy;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The pull is the contract enforcement point — a record violating the
 * supplier contract is rejected WHOLE into quarantine (nothing silently
 * truncated). The pull batches — one transaction per PAGE, with multi-row
 * upsertRawMany/appendMany, and the supplier cursor is persisted AFTER the
 * page is durably written. Records over the inline threshold are tiered
 * WRITE-AHEAD (blob PUT before the page transaction).
 */
final class IngestSupplierTest extends TestCase
{
    public function testContractViolationRejectsTheWholeRecordIntoQuarantine(): void
    {
        $outbox = $this->outbox();
        $unitOfWork = $this->unitOfWork();
        $links = $this->links();
        $quarantine = $this->quarantine();
        $counter = $this->counter();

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
                        supplierHotelId: 'S1-H-000009',
                        name: 'Hotel',
                        city: 'Moscow',
                        address: null,
                        latitude: '55.7',
                        longitude: '37.6',
                        starRating: 4,
                        description: str_repeat('d', 15_000),
                        checkInTime: null,
                        checkOutTime: null,
                        photos: [],
                        amenities: [],
                        rooms: [],
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Hotel'],
                        rawBody: '{"name":"Hotel"}',
                    ),
                    new NormalizedHotel(
                        supplierCode: 's1',
                        supplierHotelId: 'S1-H-000010',
                        name: 'Compliant',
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
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:04Z'),
                        rawPayload: ['name' => 'Compliant'],
                        rawBody: '{"name":"Compliant"}',
                    ),
                ], null);
            }
        };

        $ingest = $this->ingest($unitOfWork, $links, $outbox, $this->cursorStore(), $quarantine, $counter);

        // the violating record is rejected, the compliant one still flows
        self::assertSame(1, $ingest->ingest('s1', $source));

        self::assertCount(1, $quarantine->records);
        self::assertSame(RejectionReason::DescriptionTooLong, $quarantine->records[0]->rejectionReason);
        self::assertSame('S1-H-000009', $quarantine->records[0]->supplierHotelId);
        self::assertSame(1, $counter->counts['ingestion.quarantined'] ?? 0);

        self::assertCount(1, $outbox->payloads);
        $event = unserialize($outbox->payloads[0], ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);
        self::assertSame('Compliant', $event->name);
        self::assertNull($event->description);
    }

    public function testAdapterLevelRejectsFlowThroughTheSameQuarantineSink(): void
    {
        $quarantine = $this->quarantine();
        $counter = $this->counter();
        $links = new class implements SupplierHotelLinkRepositoryInterface {
            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function upsertRaw(string $supplierCode, string $supplierHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
            }

            public function linkToCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId): void
            {
            }
        };

        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage(
                    hotels: [],
                    nextCursor: 'cursor-advances',
                    rejected: [
                        new RejectedRecord('s1', null, RejectionReason::MalformedJson, 'not JSON', 'garbage-line'),
                        new RejectedRecord('s1', 'S1-H-000043', RejectionReason::MissingField, 'missing name', '{"supplier_hotel_id":"S1-H-000043"}'),
                    ],
                );
            }
        };

        $ingest = $this->ingest($this->unitOfWork(), $links, $this->outbox(), $this->cursorStore(), $quarantine, $counter);

        self::assertSame(0, $ingest->ingest('s1', $source));

        self::assertCount(2, $quarantine->records, 'rejects are data — both are quarantined');

        $first = $quarantine->records[0];
        self::assertSame(RejectionReason::MalformedJson, $first->rejectionReason);
        self::assertSame('unparseable:' . substr(hash('sha256', 'garbage-line'), 0, 16), $first->supplierHotelId);
        self::assertSame('garbage-line', $first->body);
        self::assertSame(hash('sha256', 'garbage-line'), $first->sha256);

        $second = $quarantine->records[1];
        self::assertSame(RejectionReason::MissingField, $second->rejectionReason);
        self::assertSame('S1-H-000043', $second->supplierHotelId, 'a parseable id is kept, not derived');

        self::assertSame(2, $counter->counts['ingestion.quarantined'] ?? 0);
    }

    public function testBatchesOneTransactionPerPage(): void
    {
        $outbox = $this->outbox();
        $unitOfWork = $this->unitOfWork();
        $links = new class implements SupplierHotelLinkRepositoryInterface {
            public int $batches = 0;
            public int $rowsInLastBatch = 0;

            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function upsertRaw(string $supplierCode, string $supplierHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
                ++$this->batches;
                $this->rowsInLastBatch = count($rows);
            }

            public function linkToCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId): void
            {
            }
        };

        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage($this->hotels('a', 'b'), 'cursor-2');     // page 1
                yield new PullPage($this->hotels('c'), null);               // page 2, final
            }

            /**
             * @return list<NormalizedHotel>
             */
            private function hotels(string ...$ids): array
            {
                return array_map(
                    fn (string $id): NormalizedHotel => new NormalizedHotel(
                        supplierCode: 's1',
                        supplierHotelId: 'S1-H-0000' . $id,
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
                        amenities: [],
                        rooms: [],
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Hotel'],
                        rawBody: '{"name":"Hotel"}',
                    ),
                    $ids,
                );
            }
        };

        $store = $this->cursorStore();
        $ingest = $this->ingest($unitOfWork, $links, $outbox, $store, $this->quarantine(), $this->counter());
        self::assertSame(3, $ingest->ingest('s1', $source));

        self::assertSame(2, $unitOfWork->transactions);          // one tx per PAGE, not per hotel
        self::assertSame(2, $links->batches);                    // upsertRawMany per page
        self::assertCount(3, $outbox->payloads);                 // all events appended

        // the cursor was persisted for the non-final page only, AFTER its tx
        self::assertSame(['cursor-2'], $store->written['s1'] ?? null);
    }

    public function testPersistedCursorIsPassedToTheSource(): void
    {
        $received = null;
        $source = new class($received) implements CatalogSourceInterface {
            public ?string $receivedCursor = null;

            public function __construct(public ?string $cursor)
            {
            }

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                $this->receivedCursor = $cursor;

                yield new PullPage([], null);
            }
        };

        $store = $this->cursorStore(['s1' => 'stored-cursor']);
        $ingest = $this->ingest($this->unitOfWork(), $this->links(), $this->outbox(), $store, $this->quarantine(), $this->counter());

        $ingest->ingest('s1', $source, $store->get('s1'));

        self::assertSame('stored-cursor', $source->receivedCursor);
    }

    public function testACursorPersistFailureAbortsThePull(): void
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
                        supplierHotelId: 'S1-H-000001',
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
                        amenities: [],
                        rooms: [],
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Hotel'],
                        rawBody: '{"name":"Hotel"}',
                    ),
                ], 'cursor-1');
            }
        };

        $failingStore = new class implements SupplierPullCursorStoreInterface {
            public function get(string $supplierCode): ?string
            {
                return null;
            }

            public function set(string $supplierCode, string $cursor): void
            {
                throw new \RuntimeException('redis down');
            }
        };

        $ingest = $this->ingest($this->unitOfWork(), $this->links(), $this->outbox(), $failingStore, $this->quarantine(), $this->counter());

        $this->expectException(\App\IngestionFeature\Domain\Exception\SupplierPullFailedException::class);
        $this->expectExceptionMessage('cursor could not be persisted');

        $ingest->ingest('s1', $source);
    }

    public function testHugeRecordIsTieredWriteAheadWithARef(): void
    {
        $events = [];
        $blobStore = $this->blobStore($events);
        $links = $this->links();
        $unitOfWork = $this->unitOfWork($events);
        $counter = $this->counter();

        $body = str_repeat('x', 300_000); // > 256 KiB inline threshold, < 16 MiB s4 contract

        $source = new class($body) implements CatalogSourceInterface {
            public function __construct(private readonly string $body)
            {
            }

            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage([
                    new NormalizedHotel(
                        supplierCode: 's4',
                        supplierHotelId: 'S4-H-000010',
                        name: 'Rich Hotel',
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
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Rich Hotel', 'media' => $this->body],
                        rawBody: $this->body,
                    ),
                ], null);
            }
        };

        $ingest = $this->ingest($unitOfWork, $links, $this->outbox(), $this->cursorStore(), $this->quarantine(), $counter, $blobStore);
        self::assertSame(1, $ingest->ingest('s4', $source));

        // write-ahead: the blob PUT happened BEFORE the page transaction began
        self::assertSame(1, $blobStore->puts);
        self::assertSame(['blob-put', 'tx-begin'], $events, 'the PUT must precede the transaction');

        $objectKey = hash('sha256', $body) . '.zst';
        self::assertArrayHasKey($objectKey, $blobStore->objects);
        self::assertStringStartsWith('compressed:', $blobStore->objects[$objectKey]);

        // the snapshot carries the ref, not the payload
        $batch = $links->lastBatch;
        self::assertCount(1, $batch);
        $snapshot = $batch[0];
        self::assertInstanceOf(SupplierHotelLinkSnapshot::class, $snapshot);
        self::assertNull($snapshot->rawPayload);
        self::assertNotNull($snapshot->rawPayloadRef);
        self::assertSame($objectKey, $snapshot->rawPayloadRef->objectKey);
        self::assertSame(strlen($body), $snapshot->rawPayloadRef->sizeBytes);
        self::assertSame(hash('sha256', $body), $snapshot->rawPayloadRef->sha256);
        self::assertTrue($snapshot->rawPayloadRef->compressed);

        self::assertSame(1, $counter->counts['ingestion.tiered'] ?? 0);
    }

    public function testSmallRecordStaysInlineAndNeverTouchesTheBlobStore(): void
    {
        $blobStore = $this->blobStore();
        $links = $this->links();

        $source = new class implements CatalogSourceInterface {
            public function pullShape(): PullShape
            {
                return PullShape::PerPage;
            }

            public function pull(?string $cursor = null): \Generator
            {
                yield new PullPage([
                    new NormalizedHotel(
                        supplierCode: 's4',
                        supplierHotelId: 'S4-H-000001',
                        name: 'Small',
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
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Small'],
                        rawBody: '{"name":"Small"}',
                    ),
                ], null);
            }
        };

        $ingest = $this->ingest($this->unitOfWork(), $links, $this->outbox(), $this->cursorStore(), $this->quarantine(), $this->counter(), $blobStore);
        self::assertSame(1, $ingest->ingest('s4', $source));

        self::assertSame(0, $blobStore->puts, 'small records must stay inline');
        self::assertNotNull($links->lastBatch[0]->rawPayload);
        self::assertNull($links->lastBatch[0]->rawPayloadRef);
    }

    /**
     * @return QuarantineStoreInterface&object{records: list<QuarantinedRecord>}
     */
    private function quarantine(): QuarantineStoreInterface
    {
        return new class implements QuarantineStoreInterface {
            /** @var list<QuarantinedRecord> */
            public array $records = [];

            public function record(QuarantinedRecord $record): void
            {
                $this->records[] = $record;
            }
        };
    }

    /**
     * @return CounterInterface&object{counts: array<string, int>}
     */
    private function counter(): CounterInterface
    {
        return new class implements CounterInterface {
            /** @var array<string, int> */
            public array $counts = [];

            public function increment(string $metric, int $delta = 1): void
            {
                $this->counts[$metric] = ($this->counts[$metric] ?? 0) + $delta;
            }
        };
    }

    /**
     * @param list<string>|null $events
     *
     * @return BlobStoreInterface&object{puts: int, objects: array<string, string>}
     */
    private function blobStore(?array &$events = null): BlobStoreInterface
    {
        return new class($events) implements BlobStoreInterface {
            public int $puts = 0;

            /** @var array<string, string> */
            public array $objects = [];

            /**
             * @param list<string>|null $events
             */
            public function __construct(public ?array &$events = null)
            {
            }

            public function put(string $objectKey, string $body): void
            {
                $this->puts++;
                $this->objects[$objectKey] = $body;
                $this->events[] = 'blob-put';
            }

            public function get(string $objectKey): string
            {
                return $this->objects[$objectKey];
            }

            public function list(): iterable
            {
                foreach ($this->objects as $key => $body) {
                    yield new BlobObject($key, strlen($body), null);
                }
            }

            public function delete(string $objectKey): void
            {
                unset($this->objects[$objectKey]);
            }
        };
    }

    /**
     * @return CompressorInterface&object{compressed: list<string>}
     */
    private function compressor(): CompressorInterface
    {
        return new class implements CompressorInterface {
            /** @var list<string> */
            public array $compressed = [];

            public function compress(string $body): string
            {
                $this->compressed[] = $body;

                return 'compressed:' . $body;
            }

            public function decompress(string $blob): string
            {
                return substr($blob, strlen('compressed:'));
            }
        };
    }

    /**
     * @return OutboxRepositoryInterface&object{payloads: list<string>}
     */
    private function outbox(): OutboxRepositoryInterface
    {
        return new class implements OutboxRepositoryInterface {
            /** @var list<string> */
            public array $payloads = [];

            public function append(string $messageType, string $payload): string
            {
                $this->payloads[] = $payload;

                return 'outbox-id';
            }

            public function appendMany(string $messageType, array $payloads): void
            {
                array_push($this->payloads, ...array_values($payloads));
            }

            public function claimLocked(int $limit, int $claimExpirySeconds): ClaimedBatch
            {
                return new ClaimedBatch([], 0);
            }

            public function markPublished(array $ids): int
            {
                return 0;
            }

            public function renewClaim(array $ids): void
            {
            }
        };
    }

    /**
     * @param list<string>|null $events
     *
     * @return UnitOfWorkInterface&object{transactions: int}
     */
    private function unitOfWork(?array &$events = null): UnitOfWorkInterface
    {
        return new class($events) implements UnitOfWorkInterface {
            public int $transactions = 0;

            /**
             * @param list<string>|null $events
             */
            public function __construct(public ?array &$events = null)
            {
            }

            public function transactional(callable $operation): mixed
            {
                ++$this->transactions;
                $this->events[] = 'tx-begin';

                return $operation();
            }
        };
    }

    /**
     * @return SupplierHotelLinkRepositoryInterface&object{lastBatch: list<SupplierHotelLinkSnapshot>}
     */
    private function links(): SupplierHotelLinkRepositoryInterface
    {
        return new class implements SupplierHotelLinkRepositoryInterface {
            /** @var list<SupplierHotelLinkSnapshot> */
            public array $lastBatch = [];

            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function upsertRaw(string $supplierCode, string $supplierHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
                $this->lastBatch = $rows;
            }

            public function linkToCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId): void
            {
            }
        };
    }

    /**
     * @param array<string, string> $initial
     *
     * @return SupplierPullCursorStoreInterface&object{written: array<string, list<string>>}
     */
    private function cursorStore(array $initial = []): SupplierPullCursorStoreInterface
    {
        return new class($initial) implements SupplierPullCursorStoreInterface {
            /** @var array<string, string> */
            private array $values;

            /** @var array<string, list<string>> */
            public array $written = [];

            public function __construct(array $initial)
            {
                $this->values = $initial;
            }

            public function get(string $supplierCode): ?string
            {
                return $this->values[$supplierCode] ?? null;
            }

            public function set(string $supplierCode, string $cursor): void
            {
                $this->values[$supplierCode] = $cursor;
                $this->written[$supplierCode][] = $cursor;
            }
        };
    }

    private function ingest(
        UnitOfWorkInterface $unitOfWork,
        SupplierHotelLinkRepositoryInterface $links,
        OutboxRepositoryInterface $outbox,
        SupplierPullCursorStoreInterface $cursorStore,
        QuarantineStoreInterface $quarantine,
        CounterInterface $counter,
        ?BlobStoreInterface $blobStore = null,
    ): IngestSupplier {
        return new IngestSupplier(
            $unitOfWork,
            $links,
            $outbox,
            $cursorStore,
            $quarantine,
            new ContractValidator(),
            $counter,
            new NullLogger(),
            $blobStore ?? $this->blobStore(),
            $this->compressor(),
            new SnapshotTierPolicy(262_144),
        );
    }
}
