<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * C4: the pull is the payload normalization point — unbounded supplier fields
 * are capped BEFORE the event reaches the outbox/AMQP. Phase A+B: the pull
 * batches — one transaction per PAGE, with multi-row upsertRawMany/appendMany.
 */
final class IngestSupplierTest extends TestCase
{
    public function testCapsUnboundedPayloadBeforeEnqueueing(): void
    {
        $outbox = $this->outbox();
        $unitOfWork = $this->unitOfWork();
        $links = $this->links();
        $source = new class implements CatalogSourceInterface {
            public function pull(): iterable
            {
                yield [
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
                        photos: [
                            ...array_fill(0, 22, 'https://cdn.example/photo.jpg'),
                            str_repeat('x', 3_000), // overlong URL — dropped
                        ],
                        amenities: [],
                        rooms: [],
                        updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
                        rawPayload: ['name' => 'Hotel'],
                    ),
                ];
            }
        };

        $ingest = new IngestSupplier($unitOfWork, $links, $outbox, new NullLogger());
        self::assertSame(1, $ingest->ingest('s1', $source));

        self::assertCount(1, $outbox->payloads);
        $event = unserialize($outbox->payloads[0], ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);

        self::assertSame(10_000, mb_strlen($event->description ?? ''));
        self::assertCount(20, $event->photos);
    }

    public function testMismatchedSupplierCodeFailsLoudly(): void
    {
        $ingest = new IngestSupplier($this->unitOfWork(), $this->links(), $this->outbox(), new NullLogger());

        $source = new class implements CatalogSourceInterface {
            public function pull(): iterable
            {
                yield [new NormalizedHotel(
                    supplierCode: 's2', // the source lies about its supplier
                    supplierHotelId: 'S2-H-000001',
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
                )];
            }
        };

        $this->expectException(SupplierPullFailedException::class);
        $this->expectExceptionMessage('Pull from s1 failed');

        $ingest->ingest('s1', $source);
    }

    public function testBatchesOneTransactionPerPage(): void
    {        $outbox = $this->outbox();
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
            public function pull(): iterable
            {
                yield $this->hotels('a', 'b');     // page 1
                yield $this->hotels('c');          // page 2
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

        $ingest = new IngestSupplier($unitOfWork, $links, $outbox, new NullLogger());
        self::assertSame(3, $ingest->ingest('s1', $source));

        self::assertSame(2, $unitOfWork->transactions);          // one tx per PAGE, not per hotel
        self::assertSame(2, $links->batches);                    // upsertRawMany per page
        self::assertCount(3, $outbox->payloads);                 // all events appended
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
}
