<?php

declare(strict_types=1);

namespace App\CatalogFeature\API\Event;

/**
 * The catalog's inbound contract: one normalized supplier hotel. Published by
 * the IngestionFeature on the `ingestion` transport, handled by the canonical
 * writer. Small message — ids + normalized fields only; the raw snapshot lives
 * in `supplier_hotel_links.raw_payload` (written by the pull in the same
 * transaction).
 *
 * rooms/amenities are deliberately NOT carried: the canonical model does not
 * use them yet. They stay in the pull-side NormalizedHotel and will be re-added
 * here when a later phase canonicalizes room types.
 *
 * Versioning contract: ANY change to this shape MUST bump SCHEMA_VERSION. The
 * writer's first gate rejects mismatched versions as terminal; a shape change
 * without a bump would instead fail deep inside the writer as a retryable
 * TypeError on an uninitialized property (retry storm in `failed`).
 */
final class NormalizedHotelEvent
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param list<string> $photos
     */
    public function __construct(
        public readonly string $messageId,
        public readonly int $schemaVersion,
        public readonly string $supplierCode,
        public readonly string $supplierHotelId,
        public readonly \DateTimeImmutable $updatedAt,
        public readonly string $name,
        public readonly string $city,
        public readonly ?string $address,
        public readonly string $latitude,
        public readonly string $longitude,
        public readonly int $starRating,
        public readonly ?string $description,
        public readonly ?string $checkInTime,
        public readonly ?string $checkOutTime,
        public readonly array $photos,
    ) {
    }
}
