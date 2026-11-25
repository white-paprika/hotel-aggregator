<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\UnitOfWorkInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Stage A use case: for every pulled hotel, in ONE transaction — upsert the
 * raw snapshot into the provenance bridge and append the small normalized
 * event to the transactional outbox. The relay publishes the outbox to
 * RabbitMQ (at-least-once; the consumer's inbox dedupes).
 */
final class IngestSupplier
{
    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly OutboxRepositoryInterface $outbox,
    ) {
    }

    public function ingest(string $supplierCode, CatalogSourceInterface $source): int
    {
        $enqueued = 0;

        foreach ($source->pull() as $page) {
            foreach ($page as $hotel) {
                $event = $this->toEvent($hotel);

                $this->unitOfWork->transactional(function () use ($hotel, $event): void {
                    $this->supplierHotelLinkRepository->upsertRaw(
                        $hotel->supplierCode,
                        $hotel->supplierHotelId,
                        $hotel->rawPayload,
                    );

                    $this->outbox->append(NormalizedHotelEvent::class, serialize($event));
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
