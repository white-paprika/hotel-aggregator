<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Stage A use case: for every pulled hotel, in ONE transaction — upsert the
 * raw snapshot into the provenance bridge and append the small normalized
 * event to the transactional outbox. The relay publishes the outbox to
 * RabbitMQ (at-least-once; the consumer's inbox dedupes).
 *
 * This is the payload normalization point (C4): unbounded supplier fields are
 * capped HERE, so the outbox/AMQP never carries an oversized message.
 */
final class IngestSupplier
{
    private const MAX_DESCRIPTION_LENGTH = 10_000;
    private const MAX_PHOTOS = 20;
    private const MAX_PHOTO_URL_LENGTH = 2_048;

    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly LoggerInterface $integrationLogger,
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
        $description = $hotel->description;
        if ($description !== null && mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            $description = mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);
            $this->logCapped($hotel, 'description', self::MAX_DESCRIPTION_LENGTH);
        }

        $photos = array_values(array_filter(
            array_slice($hotel->photos, 0, self::MAX_PHOTOS),
            static fn (string $url): bool => mb_strlen($url) <= self::MAX_PHOTO_URL_LENGTH,
        ));
        if (count($hotel->photos) > count($photos)) {
            $this->logCapped($hotel, 'photos', self::MAX_PHOTOS);
        }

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
            description: $description,
            checkInTime: $hotel->checkInTime,
            checkOutTime: $hotel->checkOutTime,
            photos: $photos,
        );
    }

    private function logCapped(NormalizedHotel $hotel, string $field, int $limit): void
    {
        $this->integrationLogger->warning('Supplier payload capped at the normalization point', [
            'supplier_id' => $hotel->supplierCode,
            'supplier_hotel_id' => $hotel->supplierHotelId,
            'outcome' => 'payload_capped',
            'field' => $field,
            'limit' => $limit,
        ]);
    }
}
