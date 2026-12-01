<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\IngestionFeature\API\Service\CatalogSourceInterface;
use App\IngestionFeature\Domain\NormalizedHotel;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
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

    /**
     * Stopgap cap for the raw supplier snapshot (raw_payload): a supplier can
     * make a record arbitrarily large and jsonb has no practical limit. The
     * stored value is NOT a broken truncated string — an oversized snapshot is
     * replaced by a valid marker object (with a bounded preview), so consumers
     * can detect incompleteness. Open question: where the full snapshot should
     * live instead (see decision log — no-data-loss policy pending).
     */
    private const MAX_RAW_PAYLOAD_BYTES = 262_144;
    private const RAW_PAYLOAD_PREVIEW_BYTES = 4_096;

    /**
     * @param UnitOfWorkInterface<void> $unitOfWork
     */
    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly SupplierHotelLinkRepositoryInterface $supplierHotelLinkRepository,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly SupplierPullCursorStoreInterface $cursorStore,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function ingest(string $supplierCode, CatalogSourceInterface $source, ?string $cursor = null): int
    {
        $ingested = 0;

        foreach ($source->pull($cursor) as $page) {
            $events = array_map($this->toEvent(...), $page->hotels);
            $snapshots = array_map($this->toSnapshot(...), $page->hotels);

            $this->unitOfWork->transactional(function () use ($snapshots, $events): void {
                $this->supplierHotelLinkRepository->upsertRawMany($snapshots);
                $this->outbox->appendMany(NormalizedHotelEvent::class, array_map(
                    static fn (NormalizedHotelEvent $event): string => serialize($event),
                    $events,
                ));
            });

            $this->persistCursor($supplierCode, $page->nextCursor);

            $ingested += count($page->hotels);
        }

        return $ingested;
    }

    /**
     * The frontier advances only AFTER the page is durably written — a crash
     * or a Redis failure keeps the old cursor and the next run re-fetches the
     * page (idempotent). A null nextCursor (final page / S2) is never
     * persisted: the stored cursor stays at the last real frontier, so the
     * next run fetches rows updated after it.
     */
    private function persistCursor(string $supplierCode, ?string $nextCursor): void
    {
        if ($nextCursor === null) {
            return;
        }

        try {
            $this->cursorStore->set($supplierCode, $nextCursor);
        } catch (\Throwable $e) {
            $this->integrationLogger->warning('Pull cursor could not be persisted; next run re-fetches the page', [
                'supplier_id' => $supplierCode,
                'outcome' => 'cursor_not_persisted',
                'reason' => $e->getMessage(),
            ]);
        }
    }

    private function toSnapshot(NormalizedHotel $hotel): SupplierHotelLinkSnapshot
    {
        $raw = $hotel->rawPayload;

        try {
            $encoded = json_encode($raw, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logRawTruncated($hotel, 0, $e->getMessage());

            return new SupplierHotelLinkSnapshot($hotel->supplierCode, $hotel->supplierHotelId, [
                '_truncated' => true,
                '_reason' => 'not_json_encodable',
            ]);
        }

        if (strlen($encoded) <= self::MAX_RAW_PAYLOAD_BYTES) {
            return new SupplierHotelLinkSnapshot($hotel->supplierCode, $hotel->supplierHotelId, $raw);
        }

        $this->logRawTruncated($hotel, strlen($encoded));

        return new SupplierHotelLinkSnapshot($hotel->supplierCode, $hotel->supplierHotelId, [
            '_truncated' => true,
            '_original_bytes' => strlen($encoded),
            '_preview' => substr($encoded, 0, self::RAW_PAYLOAD_PREVIEW_BYTES),
        ]);
    }

    private function logRawTruncated(NormalizedHotel $hotel, int $originalBytes, ?string $reason = null): void
    {
        $this->integrationLogger->warning('Raw supplier snapshot truncated; raw_payload is incomplete', [
            'supplier_id' => $hotel->supplierCode,
            'supplier_hotel_id' => $hotel->supplierHotelId,
            'outcome' => 'raw_truncated',
            'original_bytes' => $originalBytes,
            'max_bytes' => self::MAX_RAW_PAYLOAD_BYTES,
            'reason' => $reason,
        ]);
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
