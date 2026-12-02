<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\EventContractValidator;
use App\CatalogFeature\Application\WriteOutcome;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\InboxClaimResult;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use App\Tests\Unit\CatalogFeature\Domain\InMemoryHotelRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CanonicalHotelWriterTest extends TestCase
{
    public function testInvalidDataReturnsTerminalOutcomeWithoutWriting(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = $this->writer($inbox, $hotels, $this->unlinkedRow());

        $result = $writer->write($this->event(starRating: 99));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::InvalidData, $result->kind);
        self::assertStringContainsString('Star rating', $result->reason ?? '');
        // the terminal outcome is produced pre-write — nothing was written
        self::assertSame(0, $inbox->consumed);
        self::assertNull($hotels->find(1));
    }

    public function testValidDataOnboardsAndReturnsSucceeded(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = $this->writer($inbox, $hotels, $this->unlinkedRow());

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
        $writer = $this->writer($inbox, $hotels, $this->unlinkedRow());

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
        $writer = $this->writer($inbox, $hotels, $this->emptyLinks());

        $result = $writer->write($this->event(starRating: 5));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::MissingLink, $result->kind);
        self::assertSame(0, $inbox->consumed);
        self::assertNull($hotels->find(1));
    }

    public function testContractViolationIsConvertedToTerminalResult(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $writer = $this->writer($inbox, $hotels, $this->emptyLinks());

        $result = $writer->write($this->event(starRating: 5, schemaVersion: 99));

        self::assertTrue($result->isTerminal());
        self::assertSame(TerminalReason::UnsupportedSchema, $result->kind);
        self::assertSame(0, $inbox->consumed);
    }

    public function testAlreadyLinkedBranchSelfHealsMissingCanonicalRowAndLogsTheAnomaly(): void
    {
        $hotels = new InMemoryHotelRepository();
        $inbox = $this->inbox(claim: true);
        $logger = $this->recordingLogger();
        // the link references canonical id 1, but the row does not exist
        $writer = $this->writer($inbox, $hotels, $this->links(new SupplierHotelLinkState(1, ['name' => 'raw'], null, 'auto', '1.00', false)), $logger);

        $result = $writer->write($this->event(starRating: 5));

        self::assertSame(WriteOutcome::Succeeded, $result->outcome);
        self::assertNotNull($hotels->find(1)); // self-healed: the upsert recreated the row
        self::assertNotEmpty($logger->records);
        self::assertStringContainsString('recreated a missing canonical row', $logger->records[0][1]);
    }

    private function writer(
        IngestionInboxRepositoryInterface $inbox,
        CanonicalHotelRepositoryInterface $hotels,
        SupplierHotelLinkRepositoryInterface $links,
        ?LoggerInterface $logger = null,
    ): CanonicalHotelWriter {
        return new CanonicalHotelWriter(
            $inbox,
            $hotels,
            $links,
            new CanonicalHotelFactory(),
            $this->unitOfWork(),
            new EventContractValidator(),
            $logger ?? new NullLogger(),
        );
    }

    /**
     * @return LoggerInterface&object{records: list<array{0: mixed, 1: string}>}
     */
    private function recordingLogger(): LoggerInterface
    {
        return new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{0: mixed, 1: string}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, $message];
            }
        };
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

            public function claim(string $messageId): InboxClaimResult
            {
                ++$this->consumed;

                return $this->claim ? InboxClaimResult::Claimed : InboxClaimResult::AlreadyClaimed;
            }
        };
    }

    private function emptyLinks(): SupplierHotelLinkRepositoryInterface
    {
        return $this->links(null);
    }

    private function unlinkedRow(): SupplierHotelLinkRepositoryInterface
    {
        return $this->links(new SupplierHotelLinkState(null, ['name' => 'raw'], null, 'auto', '1.00', false));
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

            public function upsertRaw(string $supplierCode, string $supplierHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void
            {
            }

            public function upsertRawMany(array $rows): void
            {
            }

            public function attachCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId, ?array $rawPayload, ?RawPayloadRef $rawPayloadRef = null): void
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
