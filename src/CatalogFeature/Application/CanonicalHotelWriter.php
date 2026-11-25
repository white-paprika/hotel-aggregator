<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Exception\MissingSupplierLinkException;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Exception\UnknownRoomTypeException;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Single writer of canonical data (Stage B). Its contract rests on three
 * invariants:
 *
 *  - Construct before you mutate: the golden record is fully built and
 *    validated BEFORE the first write. Data problems therefore surface as a
 *    terminal result while nothing has been written yet — there is nothing to
 *    roll back by construction, regardless of what this class grows into.
 *  - One atomic write unit: the gate + canonical rows run inside an explicit
 *    UnitOfWork transaction owned by this class — a failure there is
 *    infrastructural, rolls the whole unit back (dedupe gate included), and
 *    the transport retries the message from scratch. The atomicity is part of
 *    this code, not an ambient assumption about the caller's context.
 *  - The dedupe gate commits only together with a final outcome: success
 *    commits gate + canonical rows; a terminal outcome commits gate +
 *    failure record (see NormalizedHotelEventHandler); an infrastructural
 *    failure rolls the gate back with everything else.
 *
 * Terminal outcomes are returned as values (CanonicalWriteResult), transient
 * failures throw — the return type itself separates them.
 */
final class CanonicalHotelWriter
{
    /** @var list<\Closure(NormalizedHotelEvent): ?ContractViolation> */
    private readonly array $gates;

    public function __construct(
        private readonly IngestionInboxRepositoryInterface $ingestionInboxRepository,
        private readonly CanonicalHotelRepositoryInterface $canonicalHotelRepository,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly CanonicalHotelFactory $factory,
        private readonly UnitOfWorkInterface $unitOfWork,
    ) {
        $this->gates = [
            $this->messageIdGate(...),
            $this->schemaVersionGate(...),
            $this->supplierIdentityGate(...),
        ];
    }

    public function write(NormalizedHotelEvent $event): CanonicalWriteResult
    {
        $violation = $this->contractViolation($event);
        if ($violation !== null) {
            return CanonicalWriteResult::terminal($violation->kind, $violation->reason);
        }

        // Construct before you mutate: prepare() can only produce a terminal
        // RESULT, thrown as \DomainException — from the gate onwards only
        // infrastructural failures can throw. The write unit owns its own
        // transaction (explicit UnitOfWork, not an ambient middleware), so the
        // FOR UPDATE lock in prepare() is always meaningful and the gate +
        // canonical rows always commit or roll back together.
        try {
            return $this->unitOfWork->transactional(function () use ($event): CanonicalWriteResult {
                $prepared = $this->prepare($event);

                if (!$this->ingestionInboxRepository->tryConsume($event->messageId)) {
                    // duplicate: the final outcome for this message already exists
                    return CanonicalWriteResult::duplicate();
                }

                if ($prepared->link->hasCanonical()) {
                    $this->canonicalHotelRepository->upsertLww($prepared->hotel); // already linked: LWW apply
                } else {
                    $this->onboard($prepared->link->rawPayload, $prepared->hotel, $event);
                }

                return CanonicalWriteResult::succeeded();
            });
        } catch (\DomainException $e) {
            return CanonicalWriteResult::terminal($this->kindFor($e), $e->getMessage());
        }
    }

    /**
     * Construct-before-mutate step: read the locked link row and build the
     * validated golden record. Returns the pair ready to write, or throws
     * \DomainException for terminal conditions (missing link, invalid data) —
     * the caller converts that into a terminal result.
     *
     * The link read takes a row lock. Without it, two concurrent deliveries
     * for the same supplier hotel (different message ids, e.g. two pull runs
     * consumed by different workers) could both read canonical_hotel_id = NULL
     * and each onboard its own golden record. The lock serializes them: the
     * second worker blocks here, then sees the committed canonical id and
     * merges via LWW instead of duplicating.
     *
     * @throws MissingSupplierLinkException when the event arrived without a
     *                                      preceding pull (no link row, no raw snapshot)
     */
    private function prepare(NormalizedHotelEvent $event): PreparedCanonicalWrite
    {
        $link = $this->supplierHotelLinkRepository->findForUpdate($event->supplierCode, $event->supplierHotelId);

        if ($link === null) {
            throw new MissingSupplierLinkException($event->supplierCode, $event->supplierHotelId);
        }

        return new PreparedCanonicalWrite($link, $this->toHotel($link->canonicalHotelId, $event));
    }

    /**
     * Runs the event-contract gates in order and returns the first violation.
     * The gates are first-class callables bound once in the constructor (a
     * high-RPS write must not allocate closures per message). Adding a check
     * means adding one gate to the list — the write path never changes shape.
     */
    private function contractViolation(NormalizedHotelEvent $event): ?ContractViolation
    {
        foreach ($this->gates as $gate) {
            $violation = $gate($event);
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * The message id is the identity of the whole delivery: the inbox gate and
     * the failure record both bind it as a UUID. A malformed id would fail as
     * a "invalid UUID" DB error and retry forever in the failed queue;
     * classified here it is a plain terminal violation with a reason.
     */
    private function messageIdGate(NormalizedHotelEvent $event): ?ContractViolation
    {
        if (!Uuid::isValid($event->messageId)) {
            return new ContractViolation(TerminalReason::InvalidMessageId, sprintf(
                'Message id "%s" is not a valid UUID.',
                $event->messageId,
            ));
        }

        return null;
    }

    /**
     * Event contract gate: an event whose schema we don't understand must
     * never reach the write path. This is the version-skew defense (two
     * deployments sharing the queue): it must stay BEFORE prepare(), which
     * touches fields a differently-shaped message may not have. A shape change
     * without a SCHEMA_VERSION bump would skip this gate and fail deeper in
     * prepare() as a retryable TypeError instead.
     */
    private function schemaVersionGate(NormalizedHotelEvent $event): ?ContractViolation
    {
        if ($event->schemaVersion !== NormalizedHotelEvent::SCHEMA_VERSION) {
            return new ContractViolation(TerminalReason::UnsupportedSchema, sprintf(
                'Unsupported event schema version %d (expected %d).',
                $event->schemaVersion,
                NormalizedHotelEvent::SCHEMA_VERSION,
            ));
        }

        return null;
    }

    /**
     * The link table constrains supplier_code (8) and supplier_hotel_id (64).
     * Without this check, oversized keys would fail as "value too long" DB
     * errors and retry forever in the failed queue; classified here they are
     * plain terminal data failures with a reason.
     */
    private function supplierIdentityGate(NormalizedHotelEvent $event): ?ContractViolation
    {
        $oversized = [];
        if (mb_strlen($event->supplierCode) > 8) {
            $oversized[] = sprintf('supplier_code "%s" (> 8 chars)', $event->supplierCode);
        }
        if (mb_strlen($event->supplierHotelId) > 64) {
            $oversized[] = 'supplier_hotel_id (> 64 chars)';
        }

        if ($oversized === []) {
            return null;
        }

        return new ContractViolation(TerminalReason::InvalidData, sprintf(
            'Supplier identity exceeds column bounds: %s.',
            implode(', ', $oversized),
        ));
    }

    /**
     * 1:1 auto-onboard — a new golden record is always created together with
     * its supplier link, as one domain-named operation (raw payload was
     * already written by the pull).
     */
    private function onboard(array $rawPayload, CanonicalHotel $hotel, NormalizedHotelEvent $event): void
    {
        $newId = $this->canonicalHotelRepository->insert($hotel);
        $this->supplierHotelLinkRepository->attachCanonical(
            $event->supplierCode,
            $event->supplierHotelId,
            $newId,
            $rawPayload,
        );
    }

    private function toHotel(?int $id, NormalizedHotelEvent $event): CanonicalHotel
    {
        return $this->factory->create(
            $id,
            $event->name,
            $event->city,
            $event->address,
            $this->normalizeAddress($event->address),
            $event->latitude,
            $event->longitude,
            $event->starRating,
            $event->description,
            $event->checkInTime,
            $event->checkOutTime,
            $event->photos,
            $event->supplierCode,
            $event->updatedAt,
        );
    }

    private function kindFor(\DomainException $e): TerminalReason
    {
        if ($e instanceof UnknownRoomTypeException) {
            return TerminalReason::UnknownRoomType;
        }

        if ($e instanceof MissingSupplierLinkException) {
            return TerminalReason::MissingLink;
        }

        return TerminalReason::InvalidData; // InvalidCanonicalHotelDataException and any future domain failure
    }

    private function normalizeAddress(?string $address): ?string
    {
        if ($address === null || trim($address) === '') {
            return null;
        }

        return mb_strtolower(trim($address));
    }
}
