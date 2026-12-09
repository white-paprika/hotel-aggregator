<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain;

/**
 * Hard limits a supplier agrees to before integration. A violation is a
 * supplier bug: the record is rejected into quarantine (loudly), never
 * truncated, never partially kept. One contract per supplier — the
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
     * S1/S2/S3 share small-record limits (256 KiB). S4 legitimately allows
     * huge records — that is its reason to exist — capped at 16 MiB: above
     * the cap even S4 is rejected into quarantine. The 256 KiB *inline*
     * threshold is NOT here: it is a storage policy (SnapshotTierPolicy),
     * not a contract limit. An unknown supplier code is a configuration bug
     * — fail fast instead of silently assuming small-record limits.
     */
    public static function for(string $supplierCode): self
    {
        return match ($supplierCode) {
            's4' => new self(
                supplierCode: $supplierCode,
                maxRecordBytes: 16 * 1024 * 1024, // 16 MiB
                maxDescriptionChars: 10_000,
                maxPhotos: 20,
                maxPhotoUrlChars: 2_048,
                maxRooms: 500,
            ),
            's1', 's2', 's3' => new self(
                supplierCode: $supplierCode,
                maxRecordBytes: 262_144, // 256 KiB
                maxDescriptionChars: 10_000,
                maxPhotos: 20,
                maxPhotoUrlChars: 2_048,
                maxRooms: 500,
            ),
            default => throw new \InvalidArgumentException(sprintf('Unknown supplier "%s".', $supplierCode)),
        };
    }
}
