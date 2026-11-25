<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Entity\CanonicalHotel;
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
 *     and validated before the first write; a terminal data failure
 *     (InvalidCanonicalHotelDataException) leaves nothing half-written
 *     by construction.
 *  R2 one transaction = one atomic write unit — only the writes run inside
 *     the doctrine_transaction middleware; anything thrown here is transient
 *     and rolls the whole unit back (gate included), so a retry re-consumes.
 *  R3 the dedupe gate commits only together with a final outcome — success
 *     commits gate + writes; the terminal path commits gate + failure record
 *     (see NormalizedHotelEventHandler); a transient failure rolls the gate
 *     back with everything else.
 *  R4 classify before catching — terminal InvalidCanonicalHotelDataException
 *     vs transient: the class thrown decides the fate (ack + record vs retry).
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

    public function write(NormalizedHotelEvent $event): void
    {
        // R1 — reads + pure construction, no writes (validation-first).
        $link = $this->supplierHotelLinkRepository->find($event->supplierCode, $event->supplierHotelId);
        $hotel = $this->toHotel($link?->canonicalHotelId, $event);

        // R2/R3 — the atomic write unit begins here.
        if (!$this->ingestionInboxRepository->tryConsume($event->messageId)) {
            return; // already processed: no-op
        }

        if ($link?->hasCanonical()) {
            $this->canonicalHotelRepository->upsertLww($hotel); // already linked: LWW apply
        } else {
            $this->onboard($link?->rawPayload ?? [], $hotel, $event);
        }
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

    private function normalizeAddress(?string $address): ?string
    {
        if ($address === null || trim($address) === '') {
            return null;
        }

        return mb_strtolower(trim($address));
    }
}
