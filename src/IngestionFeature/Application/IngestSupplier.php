<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\Exception\SupplierPullFailedException;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Stage A use case: per PAGE of pulled hotels, in ONE transaction — upsert
 * the raw snapshots into the provenance bridge (multi-row) and append the
 * normalized events to the transactional outbox (multi-row). The relay
 * publishes the outbox to RabbitMQ (at-least-once; the consumer's inbox
 * dedupes). A failed page transaction rolls the whole page back and the
 * next pull re-fetches it from the supplier cursor — idempotent by design.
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
        $ingested = 0;

        foreach ($source->pull() as $page) {
            $events = array_map(function (NormalizedHotel $hotel) use ($supplierCode): NormalizedHotelEvent {
                $this->assertSameSupplier($hotel, $supplierCode);

                return $this->toEvent($hotel);
            }, $page);

            $snapshots = array_map($this->toSnapshot(...), $page);

            $this->unitOfWork->transactional(function () use ($snapshots, $events): void {
                $this->supplierHotelLinkRepository->upsertRawMany($snapshots);
                $this->outbox->appendMany(NormalizedHotelEvent::class, array_map(
                    static fn (NormalizedHotelEvent $event): string => serialize($event),
                    $events,
                ));
            });

            $ingested += count($page);
        }

        return $ingested;
    }

    /**
     * A source miswired for the requested supplier would silently write
     * mislabeled data — make it a loud pull failure instead.
     */
    private function assertSameSupplier(NormalizedHotel $hotel, string $supplierCode): void
    {
        if ($hotel->supplierCode !== $supplierCode) {
            throw new SupplierPullFailedException($supplierCode, sprintf(
                'source returned a hotel of supplier "%s"',
                $hotel->supplierCode,
            ));
        }
    }

    private function toSnapshot(NormalizedHotel $hotel): SupplierHotelLinkSnapshot
    {
        return new SupplierHotelLinkSnapshot(
            $hotel->supplierCode,
            $hotel->supplierHotelId,
            $hotel->rawPayload,
        );
    }

    /**
     * The C4 normalization point: caps supplier fields and assembles the
     * small event that goes to the outbox.
     */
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
            description: $this->capDescription($hotel),
            checkInTime: $hotel->checkInTime,
            checkOutTime: $hotel->checkOutTime,
            photos: $this->capPhotos($hotel),
        );
    }

    private function capDescription(NormalizedHotel $hotel): ?string
    {
        $description = $hotel->description;

        if ($description !== null && mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            $this->logCapped($hotel, 'description', self::MAX_DESCRIPTION_LENGTH);

            return mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);
        }

        return $description;
    }

    /**
     * @return list<string>
     */
    private function capPhotos(NormalizedHotel $hotel): array
    {
        $photos = array_values(array_filter(
            array_slice($hotel->photos, 0, self::MAX_PHOTOS),
            static fn (string $url): bool => mb_strlen($url) <= self::MAX_PHOTO_URL_LENGTH,
        ));

        if (count($hotel->photos) > self::MAX_PHOTOS) {
            $this->logCapped($hotel, 'photos', self::MAX_PHOTOS);
        } elseif (count($hotel->photos) > count($photos)) {
            $this->logCapped($hotel, 'photo_url_length', self::MAX_PHOTO_URL_LENGTH);
        }

        return $photos;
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
