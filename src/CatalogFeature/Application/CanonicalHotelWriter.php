<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Factory\CanonicalHotelFactory;
use App\CatalogFeature\Domain\Port\HotelMatcher;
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
        private readonly HotelMatcher $hotelMatcher,
        private readonly CanonicalHotelRepositoryInterface $hotels,
        private readonly SupplierHotelLinkRepositoryInterface $links,
        private readonly CanonicalHotelFactory $factory,
    ) {
    }

    public function write(NormalizedHotelEvent $event): void
    {
        // 1. Dedupe gate — same transaction as the canonical writes.
        if (!$this->inbox->tryConsume($event->messageId)) {
            return; // already processed: no-op
        }

        // 2. Resolve the golden record (v1: deterministic link lookup).
        $link = $this->links->find($event->supplierCode, $event->supplierHotelId);
        $canonicalId = $link?->canonicalHotelId;

        if ($canonicalId !== null) {
            // Existing golden record → atomic last-write-wins.
            $this->hotels->upsertLww($this->toHotel($canonicalId, $event));

            return;
        }

        // 3. Auto-onboard (1:1): new golden record + link (raw written by the pull).
        $newId = $this->hotels->insert($this->toHotel(null, $event));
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
