<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * C4: the pull is the payload normalization point — unbounded supplier fields
 * are capped BEFORE the event reaches the outbox/AMQP.
 */
final class IngestSupplierTest extends TestCase
{
    public function testCapsUnboundedPayloadBeforeEnqueueing(): void
    {
        $outbox = new class implements OutboxRepositoryInterface {
            public string $lastPayload = '';

            public function append(string $messageType, string $payload): string
            {
                $this->lastPayload = $payload;

                return 'outbox-id';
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

        $unitOfWork = new class implements UnitOfWorkInterface {
            public function transactional(callable $operation): mixed
            {
                return $operation();
            }
        };

        $links = new class implements SupplierHotelLinkRepositoryInterface {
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

            public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, array $rawPayload): void
            {
            }
        };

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

        $event = unserialize($outbox->lastPayload, ['allowed_classes' => true]);
        self::assertInstanceOf(NormalizedHotelEvent::class, $event);

        self::assertSame(10_000, mb_strlen($event->description ?? ''));
        self::assertCount(20, $event->photos);
    }
}
