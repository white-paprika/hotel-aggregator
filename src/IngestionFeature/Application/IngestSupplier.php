<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\NormalizedHotel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Stage A use case: for every pulled hotel, in ONE transaction — upsert the
 * raw snapshot into the provenance bridge and dispatch the small normalized
 * event. Both writes commit together on the same connection: the Doctrine
 * transport is the outbox (no dual-write, no relay).
 */
final class IngestSupplier
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SupplierHotelLinkRepositoryInterface $links,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function ingest(string $supplierCode, CatalogSourceInterface $source): int
    {
        $enqueued = 0;

        foreach ($source->pull() as $page) {
            foreach ($page as $hotel) {
                $this->entityManager->wrapInTransaction(function () use ($hotel): void {
                    $this->links->upsertRaw(
                        $hotel->supplierCode,
                        $hotel->supplierHotelId,
                        $hotel->rawPayload,
                    );

                    $this->messageBus->dispatch($this->toEvent($hotel));
                });

                ++$enqueued;
            }
        }

        return $enqueued;
    }

    private function toEvent(NormalizedHotel $hotel): NormalizedHotelEvent
    {
        return new NormalizedHotelEvent(
            messageId: (string) Uuid::v7(),
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: $hotel->supplierCode,
            supplierHotelId: $hotel->supplierHotelId,
            updatedAt: $hotel->updatedAt,
            name: $hotel->name,
            city: $hotel->city,
            address: $hotel->address,
            latitude: $hotel->latitude,
            longitude: $hotel->longitude,
            starRating: $hotel->starRating,
            description: $hotel->description,
            checkInTime: $hotel->checkInTime,
            checkOutTime: $hotel->checkOutTime,
            photos: $hotel->photos,
            amenities: $hotel->amenities,
            rooms: $hotel->rooms,
        );
    }
}
