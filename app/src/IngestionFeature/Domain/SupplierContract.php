<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Hard limits a supplier agrees to before integration. A violation is a
 * supplier bug: the record is rejected into quarantine (loudly), never
 * truncated, never partially kept. One contract per supplier — the C4
 * normalization point VALIDATES against these instead of capping fields.
 */
final class SupplierContract
{
    public function __construct(
        public readonly string $supplierCode,
        public readonly int $maxRecordBytes,
        public readonly int $maxDescriptionChars,
        public readonly int $maxPhotos,
        public readonly int $maxPhotoUrlChars,
        public readonly int $maxRooms,
    ) {
    }

    /**
     * S1/S2/S3 share the same limits today; S4 (tiered storage) gets its own.
     */
    public static function for(string $supplierCode): self
    {
        return new self(
            supplierCode: $supplierCode,
            maxRecordBytes: 262_144, // 256 KiB — the old stopgap cap becomes a reject limit
            maxDescriptionChars: 10_000,
            maxPhotos: 20,
            maxPhotoUrlChars: 2_048,
            maxRooms: 500,
        );
    }
}
