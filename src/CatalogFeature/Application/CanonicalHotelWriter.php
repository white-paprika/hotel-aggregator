<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Exception\InvalidCanonicalHotelDataException;
use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Exception\UnknownRoomTypeException;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;

/**
 * Single writer of canonical data (Stage B). Demonstrates the four
 * domain-write disciplines (docs/phase2-review.md §15 "Domain-write
 * discipline"):
 *
 *  R1 transform before you mutate — the golden record is fully constructed
 *     and validated before the first write; a terminal data failure is
 *     returned as CanonicalWriteResult::terminal() before anything is written,
 *     so nothing is left half-written by construction.
 *  R2 one transaction = one atomic write unit — only the writes run inside
 *     the doctrine_transaction middleware; anything thrown here is transient
 *     and rolls the whole unit back (gate included), so a retry re-consumes.
 *  R3 the dedupe gate commits only together with a final outcome — success
 *     commits gate + writes; the terminal path commits gate + failure record
 *     (see NormalizedHotelEventHandler); a transient failure rolls the gate
 *     back with everything else.
 *  R4 classify the outcome — terminal outcomes are returned as values here;
 *     transient failures still throw. The handler records the terminal value
 *     and lets everything else propagate to the retry strategy.
 */
final class CanonicalHotelWriter
{
    public function __construct(
        private readonly IngestionInboxRepositoryInterface $ingestionInboxRepository,
        private readonly CanonicalHotelRepositoryInterface $canonicalHotelRepository,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly CanonicalHotelFactory $factory,
    ) {
    }

    public function write(NormalizedHotelEvent $event): CanonicalWriteResult
    {
        // B2 — event contract gate: an event we don't understand must never
        // reach the write path.
        if ($event->schemaVersion !== NormalizedHotelEvent::SCHEMA_VERSION) {
            return CanonicalWriteResult::terminal(TerminalReason::UnsupportedSchema, sprintf(
                'Unsupported event schema version %d (expected %d).',
                $event->schemaVersion,
                NormalizedHotelEvent::SCHEMA_VERSION,
            ));
        }

        // A2 — link identity bounds (column limits): oversized keys would fail
        // as "value too long" DB errors and retry forever in `failed`;
        // classify them here as terminal data failures.
        if (mb_strlen($event->supplierCode) > 8 || mb_strlen($event->supplierHotelId) > 64) {
            return CanonicalWriteResult::terminal(TerminalReason::InvalidData, sprintf(
                'Supplier identity exceeds column bounds (code "%s" > 8 or hotel id > 64 chars).',
                $event->supplierCode,
            ));
        }

        // R1 — transform before you mutate: terminal outcomes are produced
        // here, before any write, as values. After this block, only transient
        // failures can throw — the result type makes the pre-write rule
        // structural (the terminal/transient boundary is the try/catch shape).
        try {
            // A1 — FOR UPDATE: two concurrent deliveries for the same supplier
            // hotel (different message ids, e.g. two pull runs consumed by
            // different workers) would both read canonical_hotel_id = NULL and
            // onboard two golden records. The lock serializes them on the link
            // row: the second worker blocks here, then sees the committed
            // canonical id and merges via LWW instead of duplicating.
            $link = $this->supplierHotelLinkRepository->findForUpdate($event->supplierCode, $event->supplierHotelId);

            // D2 — the pull always writes the link (with the raw snapshot) in
            // the same transaction as the event; an event without one is a
            // pipeline anomaly. Strict: terminal, never a link with an empty
            // raw_payload (silent provenance loss).
            if ($link === null) {
                return CanonicalWriteResult::terminal(TerminalReason::MissingLink, sprintf(
                    'No supplier link for %s/%s — event without a preceding pull.',
                    $event->supplierCode,
                    $event->supplierHotelId,
                ));
            }

            $hotel = $this->toHotel($link->canonicalHotelId, $event);
        } catch (\DomainException $e) {
            return CanonicalWriteResult::terminal($this->kindFor($e), $e->getMessage());
        }

        // R2/R3 — the atomic write unit begins here.
        if (!$this->ingestionInboxRepository->tryConsume($event->messageId)) {
            return CanonicalWriteResult::succeeded(); // already processed: idempotent success
        }

        if ($link->hasCanonical()) {
            $this->canonicalHotelRepository->upsertLww($hotel); // already linked: LWW apply
        } else {
            $this->onboard($link->rawPayload, $hotel, $event);
        }

        return CanonicalWriteResult::succeeded();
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
