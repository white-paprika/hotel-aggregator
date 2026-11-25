<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\WriteOutcome;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use App\Tests\Unit\CatalogFeature\Domain\InMemoryHotelRepository;
use PHPUnit\Framework\TestCase;

final class CanonicalHotelWriterTest extends TestCase
{
    public function testInvalidDataReturnsTerminalOutcomeWithoutWriting(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->unlinkedRow(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 99));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::InvalidData, $result->kind);
        self::assertStringContainsString('Star rating', $result->reason ?? '');
        // R1: the terminal outcome is produced pre-write — nothing was written
        self::assertSame(0, $inbox->consumed);
        self::assertNull($hotels->find(1));
    }

    public function testValidDataOnboardsAndReturnsSucceeded(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->unlinkedRow(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5));

        self::assertFalse($result->isTerminal());
        self::assertNull($result->reason);
        self::assertSame(1, $inbox->consumed);
        self::assertNotNull($hotels->find(1));
    }

    public function testDuplicateDeliveryReturnsDuplicateOutcomeWithoutReWriting(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: false); // gate already consumed
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->unlinkedRow(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5));

        self::assertSame(WriteOutcome::Duplicate, $result->outcome);
        self::assertFalse($result->isTerminal());
        self::assertSame(1, $inbox->consumed);
        self::assertNull($hotels->find(1));
    }

    public function testMissingLinkIsTerminalNotSilentlyOnboarded(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->emptyLinks(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::MissingLink, $result->kind);
        self::assertSame(0, $inbox->consumed);
        self::assertNull($hotels->find(1));
    }

    public function testUnsupportedSchemaVersionIsTerminalWithoutWrites(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->emptyLinks(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5, schemaVersion: 99));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::UnsupportedSchema, $result->kind);
        self::assertStringContainsString('schema version', $result->reason ?? '');
        self::assertSame(0, $inbox->consumed);
    }

    public function testOverlongSupplierIdentityIsTerminalWithoutWrites(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->emptyLinks(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5, supplierHotelId: str_repeat('x', 100)));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::InvalidData, $result->kind);
        self::assertSame(0, $inbox->consumed);
    }

    public function testMalformedMessageIdIsTerminalWithoutWrites(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = new CanonicalHotelWriter($inbox, $hotels, $this->emptyLinks(), new CanonicalHotelFactory(), $this->unitOfWork());

        $result = $writer->write($this->event(starRating: 5, messageId: 'not-a-uuid'));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::InvalidMessageId, $result->kind);
        self::assertStringContainsString('not a valid UUID', $result->reason ?? '');
        self::assertSame(0, $inbox->consumed);
    }

    /**
     * @return IngestionInboxRepositoryInterface&object{consumed: int}
     */
    private function inbox(bool $claim): IngestionInboxRepositoryInterface
    {
        return new class($claim) implements IngestionInboxRepositoryInterface {
            public int $consumed = 0;

            public function __construct(private readonly bool $claim)
            {
            }

            public function tryConsume(string $messageId): bool
            {
                ++$this->consumed;

                return $this->claim;
            }
        };
    }

    private function emptyLinks(): SupplierHotelLinkRepositoryInterface
    {
        return $this->links(null);
    }

    private function unlinkedRow(): SupplierHotelLinkRepositoryInterface
    {
        return $this->links(new SupplierHotelLinkState(null, ['name' => 'raw'], 'auto', '1.00', false));
    }

    private function links(?SupplierHotelLinkState $state): SupplierHotelLinkRepositoryInterface
    {
        return new class($state) implements SupplierHotelLinkRepositoryInterface {
            public function __construct(private readonly ?SupplierHotelLinkState $state)
            {
            }

            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return $this->state;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return $this->state;
            }

            public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
            {
            }

            public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, array $rawPayload): void
            {
            }
        };
    }

    private function unitOfWork(): UnitOfWorkInterface
    {
        return new class implements UnitOfWorkInterface {
            public function transactional(callable $operation): mixed
            {
                return $operation();
            }
        };
    }

    private function event(
        int $starRating,
        int $schemaVersion = NormalizedHotelEvent::SCHEMA_VERSION,
        string $supplierHotelId = 'S1-H-000042',
        string $messageId = '01a00000-0000-7000-8000-000000000000',
    ): NormalizedHotelEvent {
        return new NormalizedHotelEvent(
            messageId: $messageId,
            schemaVersion: $schemaVersion,
            supplierCode: 's1',
            supplierHotelId: $supplierHotelId,
            updatedAt: new \DateTimeImmutable('2026-01-01T00:10:03Z'),
            name: 'Hotel',
            city: 'Moscow',
            address: null,
            latitude: '55.7',
            longitude: '37.6',
            starRating: $starRating,
            description: null,
            checkInTime: null,
            checkOutTime: null,
            photos: [],
        );
    }
}
