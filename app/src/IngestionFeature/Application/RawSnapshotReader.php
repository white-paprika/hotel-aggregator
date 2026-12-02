<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\IngestionFeature\Domain\Exception\BlobNotFoundException;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use App\IngestionFeature\Domain\Repository\CompressorInterface;

/**
 * Slow-path reader for raw snapshots (audit / rediff / troubleshooting).
 * Inline rows are re-encoded from the jsonb column; tiered rows fetch the
 * blob and decompress it, verifying the content hash from the pointer. The
 * HOT path never touches this service — canonical rows are built from the
 * normalized event.
 */
final class RawSnapshotReader
{
    public function __construct(
        private readonly SupplierHotelLinkRepositoryInterface $links,
        private readonly BlobStoreInterface $blobStore,
        private readonly CompressorInterface $compressor,
    ) {
    }

    /**
     * @return array{body: string, ref: ?RawPayloadRef}
     *
     * @throws BlobNotFoundException when the tiered blob is missing
     */
    public function read(string $supplierCode, string $supplierHotelId): array
    {
        $link = $this->links->find($supplierCode, $supplierHotelId);

        if ($link === null) {
            throw new \InvalidArgumentException(sprintf('No link row for %s/%s', $supplierCode, $supplierHotelId));
        }

        if ($link->rawPayloadRef === null) {
            return [
                'body' => json_encode($link->rawPayload ?? [], JSON_THROW_ON_ERROR),
                'ref' => null,
            ];
        }

        $ref = $link->rawPayloadRef;
        $blob = $this->blobStore->get($ref->objectKey);
        $body = $ref->compressed ? $this->compressor->decompress($blob) : $blob;

        if (hash('sha256', $body) !== $ref->sha256) {
            throw new \RuntimeException(sprintf(
                'Blob integrity check failed for %s: sha256 mismatch against the pointer',
                $ref->objectKey,
            ));
        }

        return ['body' => $body, 'ref' => $ref];
    }
}
