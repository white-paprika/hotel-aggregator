<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\API\Service\PullPage;
use App\IngestionFeature\API\Service\PullShape;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\ContractValidator;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\QuarantinedRecord;
use App\IngestionFeature\Domain\Repository\QuarantineStoreInterface;
use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * C4: the pull is the contract enforcement point — a record violating the
 * supplier contract is rejected WHOLE into quarantine (nothing silently
 * truncated). Phase A+B: the pull batches — one transaction per PAGE, with
 * multi-row upsertRawMany/appendMany, and the supplier cursor is persisted
 * AFTER the page is durably written.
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
                    ),
                ], null);
            }
        };

        $ingest = new IngestSupplier(
            $unitOfWork,
            $links,
            $outbox,
            $this->cursorStore(),
            $quarantine,
            new ContractValidator(),
            $counter,
            new NullLogger(),
        );

        // the violating record is rejected, the compliant one still flows
        self::assertSame(1, $ingest->ingest('s1', $source));

        self::assertCount(1, $quarantine->records);
        self::assertSame('description_too_long', $quarantine->records[0]->reasonCode);
        self::assertSame('S1-H-000009', $quarantine->records[0]->supplierHotelId);
        self::assertSame(1, $counter->counts['ingestion.quarantined'] ?? 0);

        self::assertCount(1, $outbox->payloads);
        $event = unserialize($outbox->payloads[0], ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);
        self::assertSame('Compliant', $event->name);
        self::assertNull($event->description);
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

            public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
                ++$this->batches;
                $this->rowsInLastBatch = count($rows);
            }

            public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, array $rawPayload): void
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
                    ),
                    $ids,
                );
            }
        };

        $store = $this->cursorStore();
        $ingest = new IngestSupplier($unitOfWork, $links, $outbox, $store, $this->quarantine(), new ContractValidator(), $this->counter(), new NullLogger());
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
        $ingest = new IngestSupplier($this->unitOfWork(), $this->links(), $this->outbox(), $store, $this->quarantine(), new ContractValidator(), $this->counter(), new NullLogger());

        $ingest->ingest('s1', $source, $store->get('s1'));

        self::assertSame('stored-cursor', $source->receivedCursor);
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
     * @return UnitOfWorkInterface&object{transactions: int}
     */
    private function unitOfWork(): UnitOfWorkInterface
    {
        return new class implements UnitOfWorkInterface {
            public int $transactions = 0;

            public function transactional(callable $operation): mixed
            {
                ++$this->transactions;

                return $operation();
            }
        };
    }

    private function links(): SupplierHotelLinkRepositoryInterface
    {
        return new class implements SupplierHotelLinkRepositoryInterface {
            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
            }

            public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, array $rawPayload): void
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
}
