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
 * rooms/amenities are deliberately NOT carried (D1): the canonical model does
 * not use them yet — they stay in the pull-side NormalizedHotel and will be
 * re-added when a later phase canonicalizes room types.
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
