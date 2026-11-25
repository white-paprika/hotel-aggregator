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
use App\CatalogFeature\Domain\Repository\InboxClaimResult;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\LwwWriteResult;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;

/**
 * Single writer of canonical data (Stage B). Two contracts:
 *
 *  - The golden record is built and validated before the first write, so a
 *    terminal data problem leaves nothing half-written by construction.
 *  - Gate + canonical rows run in a transaction owned HERE (explicit
 *    UnitOfWork): an infrastructural failure rolls everything back — gate
 *    included — and the transport retries the message from scratch.
 *
 * Terminal outcomes are returned as values; transient failures throw.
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
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function write(NormalizedHotelEvent $event): CanonicalWriteResult
    {
        $violation = $this->eventContractValidator->violation($event);
        if ($violation !== null) {
            return CanonicalWriteResult::terminal($violation->kind, $violation->reason);
        }

        // prepare() throws \DomainException for terminal conditions (missing
        // link, invalid data) — converted to a result below. Anything else that
        // throws here is infrastructural: the transaction rolls back and the
        // transport retries.
        $lwwInsertedFor = null; // canonical id the upsert unexpectedly recreated

        try {
            $result = $this->unitOfWork->transactional(function () use ($event, &$lwwInsertedFor): CanonicalWriteResult {
                $prepared = $this->prepare($event);

                if ($this->ingestionInboxRepository->claim($event->messageId) === InboxClaimResult::AlreadyClaimed) {
                    return CanonicalWriteResult::duplicate(); // final outcome for this message already exists
                }

                if ($prepared->link->hasCanonical()) {
                    $lww = $this->canonicalHotelRepository->upsertLww($prepared->hotel);

                    if ($lww === LwwWriteResult::Inserted) {
                        $lwwInsertedFor = $prepared->link->canonicalHotelId;
                    }
                } else {
                    $this->onboard($prepared->link->rawPayload, $prepared->hotel, $event);
                }

                return CanonicalWriteResult::succeeded();
            });
        } catch (\DomainException $e) {
            return CanonicalWriteResult::terminal($this->kindFor($e), $e->getMessage());
        }

        // Log only after the transaction resolved. The FK makes an Inserted
        // impossible on this branch, so this is an anomaly signal — never a
        // claim that something happened which then rolled back.
        if ($lwwInsertedFor !== null) {
            $this->integrationLogger->warning('LWW write recreated a missing canonical row', [
                'supplier_id' => $event->supplierCode,
                'supplier_hotel_id' => $event->supplierHotelId,
                'canonical_hotel_id' => $lwwInsertedFor,
            ]);
        }

        return $result;
    }

    /**
     * Read the link row and build the validated golden record. The read takes
     * a row lock: without it, two concurrent deliveries for the same supplier
     * hotel (e.g. two pull runs on different workers) could both see
     * canonical_hotel_id = NULL and onboard two golden records — the second
     * worker blocks here, then sees the committed id and merges via LWW.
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
     * Auto-onboard: a new golden record is always created together with its
     * supplier link. The raw snapshot was already written by the pull.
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

        return TerminalReason::InvalidData; // factory failures and any future domain failure
    }

    private function normalizeAddress(?string $address): ?string
    {
        if ($address === null || trim($address) === '') {
            return null;
        }

        return mb_strtolower(trim($address));
    }
}
