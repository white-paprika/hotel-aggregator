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
    public function __construct(
        private readonly IngestionInboxRepositoryInterface $ingestionInboxRepository,
        private readonly CanonicalHotelRepositoryInterface $canonicalHotelRepository,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly CanonicalHotelFactory $factory,
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly EventContractValidator $eventContractValidator,
    ) {
    }

    public function write(NormalizedHotelEvent $event): CanonicalWriteResult
    {
        $violation = $this->eventContractValidator->violation($event);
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
