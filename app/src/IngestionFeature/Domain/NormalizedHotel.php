<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * One normalized supplier hotel, as produced by an adapter (pull-side record).
 * `rawPayload` is the full supplier snapshot — written to
 * `supplier_hotel_links.raw_payload` by the pull, never put on the queue.
 * `rawBody` is the verbatim wire text of the record (S1/S4 jsonl line, S2
 * hotel element XML, S3 the exact source slice cut from the scroll page) —
 * every size decision (contract check, tier threshold, quarantine body)
 * measures rawBody; rawPayload is decoded FROM it, never re-encoded.
 */
final class NormalizedHotel
{
    /**
     * @param list<string>               $photos
     * @param list<string>               $amenities
     * @param list<array<string, mixed>> $rooms      supplier room-type entries
     * @param array<string, mixed>       $rawPayload full supplier snapshot
     */
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $supplierHotelId,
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
        public readonly array $amenities,
        public readonly array $rooms,
        public readonly \DateTimeImmutable $updatedAt,
        public readonly array $rawPayload,
        public readonly string $rawBody,
    ) {
    }
}
