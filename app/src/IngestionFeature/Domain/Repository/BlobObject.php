<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * One object in the blob bucket, as reported by the store's list operation.
 */
final class BlobObject
{
    public function __construct(
        public readonly string $objectKey,
        public readonly int $sizeBytes,
        public readonly ?\DateTimeImmutable $lastModified,
    ) {
    }
}
