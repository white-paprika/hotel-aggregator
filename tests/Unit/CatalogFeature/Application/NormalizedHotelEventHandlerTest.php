<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\Tests\Unit\CatalogFeature\Domain\InMemoryHotelRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class NormalizedHotelEventHandlerTest extends TestCase
{
    public function testRecordsTerminalDataFailureAndDoesNotThrow(): void
    {
        $writer = new CanonicalHotelWriter(
            new class implements IngestionInboxRepositoryInterface {
                public function tryConsume(string $messageId): bool
                {
                    return true;
                }
            },
            new InMemoryHotelRepository(),
            new class implements SupplierHotelLinkRepositoryInterface {
                public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
                {
                    return null;
                }

                public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
                {
                }

                public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, array $rawPayload): void
                {
                }
            },
            new CanonicalHotelFactory(),
        );

        $failures = new class implements IngestionFailureRepositoryInterface {
            public int $recorded = 0;
            public string $lastReason = '';

            public function record(string $messageId, string $supplierCode, string $supplierHotelId, string $failureReason): string
            {
                ++$this->recorded;
                $this->lastReason = $failureReason;

                return 'failure-id';
            }
        };

        $inbox = new class implements IngestionInboxRepositoryInterface {
            public int $consumed = 0;

            public function tryConsume(string $messageId): bool
            {
                ++$this->consumed;

                return true;
            }
        };

        $handler = new NormalizedHotelEventHandler($writer, $inbox, $failures, new NullLogger());

        $event = new NormalizedHotelEvent(
            messageId: '01a00000-0000-7000-8000-000000000000',
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: 'S1-H-000077',
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            name: 'Bad Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: 99, // violates the canonical 1..5 invariant
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
            amenities: [],
            rooms: [],
        );

        $handler($event); // must not throw — terminal failure is recorded and acked

        self::assertSame(1, $failures->recorded);
        self::assertStringContainsString('Star rating', $failures->lastReason);
        // the dedupe gate is written on the terminal path too, so a redelivery no-ops
        self::assertSame(1, $inbox->consumed);
    }
}
