<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\EventContractValidator;
use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\InboxClaimResult;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use App\Tests\Unit\CatalogFeature\Domain\InMemoryHotelRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class NormalizedHotelEventHandlerTest extends TestCase
{
    private const MESSAGE_ID = '01a00000-0000-7000-8000-000000000000';

    public function testRecordsTerminalDataFailureAndDoesNotThrow(): void
    {
        $failures = $this->failureRepository();
        $inbox = $this->inbox(claim: true);
        $counter = $this->counter();
        $handler = $this->handler($inbox, $failures, $this->unlinkedRow(), counter: $counter);

        $handler($this->invalidEvent()); // must not throw — terminal failure is recorded and acked

        self::assertSame(1, $failures->recorded);
        self::assertSame(TerminalReason::InvalidData, $failures->lastKind);
        self::assertStringContainsString('Star rating', $failures->lastReason);
        // the dedupe gate is written on the terminal path too, so a redelivery no-ops
        self::assertSame(1, $inbox->consumed);
        self::assertSame(1, $counter->metrics['ingestion.write.terminal.invalid_data'] ?? 0);
    }

    public function testRedeliveryAfterCommittedTerminalOutcomeDoesNotDuplicateFailureRecord(): void
    {
        $failures = $this->failureRepository();
        // the gate was already claimed by a previous delivery that committed
        // gate + failure record (or by an ack loss + redelivery)
        $inbox = $this->inbox(claim: false);
        $handler = $this->handler($inbox, $failures, $this->unlinkedRow());

        $handler($this->invalidEvent()); // must not throw, must not re-record

        self::assertSame(0, $failures->recorded);
        self::assertSame(1, $inbox->consumed);
    }

    public function testDuplicateDeliveryRetriesTheStaleFailureResolution(): void
    {
        $failures = $this->failureRepository();
        $inbox = $this->inbox(claim: true);
        $counter = $this->counter();
        // the WRITER's gate was already consumed: write() returns Duplicate —
        // a redelivery of a success whose resolution step may have failed on
        // the first delivery; the handler retries the resolution here
        $handler = $this->handler($inbox, $failures, $this->unlinkedRow(), writerInboxClaim: false, counter: $counter);

        $handler($this->validEvent()); // must not throw

        self::assertSame(0, $failures->recorded);
        self::assertSame(1, $failures->resolved);
        self::assertSame(0, $inbox->consumed);
        self::assertSame(1, $counter->metrics['ingestion.write.duplicate'] ?? 0);
    }

    public function testSuccessfulWriteMarksOpenFailuresResolved(): void
    {
        $failures = $this->failureRepository();
        $inbox = $this->inbox(claim: true);
        $counter = $this->counter();
        $handler = $this->handler($inbox, $failures, $this->unlinkedRow(), counter: $counter);

        $handler($this->validEvent()); // must not throw

        self::assertSame(0, $failures->recorded);
        self::assertSame(1, $failures->resolved);
        self::assertSame(1, $counter->metrics['ingestion.write.succeeded'] ?? 0);
    }

    public function testAnyTerminalIngestionFailureIsHandledWithoutTouchingTheHandler(): void
    {
        $failures = $this->failureRepository();
        $inbox = $this->inbox(claim: true);
        // a NEW terminal failure kind — the writer catches \DomainException,
        // not each concrete type, so the taxonomy extends without changes
        $links = new class implements SupplierHotelLinkRepositoryInterface {
            public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                return null;
            }

            public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
            {
                throw new class('Supplier zone is unknown.') extends \DomainException {};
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
        $handler = $this->handler($inbox, $failures, $links);

        $handler($this->validEvent()); // must not throw

        self::assertSame(1, $failures->recorded);
        self::assertStringContainsString('Supplier zone is unknown', $failures->lastReason);
        self::assertSame(1, $inbox->consumed);
    }

    private function handler(
        IngestionInboxRepositoryInterface $inbox,
        IngestionFailureRepositoryInterface $failures,
        SupplierHotelLinkRepositoryInterface $links,
        bool $writerInboxClaim = true,
        ?CounterInterface $counter = null,
    ): NormalizedHotelEventHandler {
        $writer = new CanonicalHotelWriter(
            new class($writerInboxClaim) implements IngestionInboxRepositoryInterface {
                public function __construct(private readonly bool $claim)
                {
                }

                public function claim(string $messageId): InboxClaimResult
                {
                    return $this->claim ? InboxClaimResult::Claimed : InboxClaimResult::AlreadyClaimed;
                }
            },
            new InMemoryHotelRepository(),
            $links,
            new CanonicalHotelFactory(),
            $this->unitOfWork(),
            new EventContractValidator(),
            new NullLogger(),
        );

        return new NormalizedHotelEventHandler(
            $writer,
            $inbox,
            $failures,
            $this->unitOfWork(),
            $counter ?? $this->counter(),
            new NullLogger(),
        );
    }

    /**
     * @return CounterInterface&object{metrics: array<string, int>}
     */
    private function counter(): CounterInterface
    {
        return new class implements CounterInterface {
            /** @var array<string, int> */
            public array $metrics = [];

            public function increment(string $metric, int $delta = 1): void
            {
                $this->metrics[$metric] = ($this->metrics[$metric] ?? 0) + $delta;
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

    /**
     * @return IngestionFailureRepositoryInterface&object{recorded: int, lastReason: string, lastKind: ?TerminalReason, resolved: int}
     */
    private function failureRepository(): IngestionFailureRepositoryInterface
    {
        return new class implements IngestionFailureRepositoryInterface {
            public int $recorded = 0;
            public string $lastReason = '';
            public ?TerminalReason $lastKind = null;
            public int $resolved = 0;

            public function record(string $messageId, string $supplierCode, string $supplierHotelId, TerminalReason $kind, string $failureReason, \DateTimeImmutable $eventUpdatedAt): string
            {
                ++$this->recorded;
                $this->lastReason = $failureReason;
                $this->lastKind = $kind;

                return 'failure-id';
            }

            public function markResolved(string $supplierCode, string $supplierHotelId, \DateTimeImmutable $updatedAt): int
            {
                ++$this->resolved;

                return 1;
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

            public function linkToCanonical(string $supplierCode, string $supplierHotelId, int $canonicalHotelId): void
            {
            }
        };
    }

    private function invalidEvent(): NormalizedHotelEvent
    {
        return $this->event(starRating: 99); // violates the canonical 1..5 invariant
    }

    private function validEvent(): NormalizedHotelEvent
    {
        return $this->event(starRating: 5);
    }

    private function event(int $starRating): NormalizedHotelEvent
    {
        return new NormalizedHotelEvent(
            messageId: self::MESSAGE_ID,
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: 'S1-H-000077',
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
