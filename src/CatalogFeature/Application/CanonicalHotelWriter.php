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
 * Single writer of canonical data (Stage B): dedupe gate → match → atomic
 * last-write-wins upsert / auto-onboard → link FK. Runs in one transaction
 * (the handler is wrapped by Messenger's doctrine_transaction middleware).
 */
final class CanonicalHotelWriter
{
    public function __construct(
        private readonly IngestionInboxRepositoryInterface $inbox,
        private readonly CanonicalHotelRepositoryInterface $hotels,
        private readonly SupplierHotelLinkRepositoryInterface $links,
        private readonly CanonicalHotelFactory $factory,
    ) {
    }

    public function write(NormalizedHotelEvent $event): void
    {
        // Phase 1 — reads + pure construction. NO writes here, so a terminal
        // data failure (InvalidCanonicalHotelDataException) leaves nothing
        // half-written by construction — no rollback contract depends on the
        // order of statements.
        $link = $this->links->find($event->supplierCode, $event->supplierHotelId);
        $hotel = $this->toHotel($link?->canonicalHotelId, $event);

        // Phase 2 — writes only. Runs inside the doctrine_transaction
        // middleware; any failure here is transient/DB and rolls the whole
        // transaction back (including the dedupe gate), so a retry re-consumes.
        if (!$this->inbox->tryConsume($event->messageId)) {
            return; // already processed: no-op
        }

        if ($link?->canonicalHotelId !== null) {
            // Existing golden record → atomic last-write-wins.
            $this->hotels->upsertLww($hotel);

            return;
        }

        // Auto-onboard (1:1): new golden record + link (raw written by the pull).
        $newId = $this->hotels->insert($hotel);
        $this->links->attachCanonical(
            $event->supplierCode,
            $event->supplierHotelId,
            $newId,
            $link?->rawPayload ?? [],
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
