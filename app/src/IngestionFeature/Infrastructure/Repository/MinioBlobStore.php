<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\Exception\BlobNotFoundException;
use App\IngestionFeature\Domain\Repository\BlobObject;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use App\Shared\Infrastructure\Storage\MinioClientFactory;

/**
 * Tiered-snapshot sink in minio (bucket `supplier-blobs`): content-addressed,
 * immutable objects — put/get/list/delete. Dumb byte transport: compression
 * and hashing are the caller's concern.
 *
 * Failure semantics: any transport exception propagates (loud); a missing
 * object surfaces as BlobNotFoundException.
 */
final class MinioBlobStore implements BlobStoreInterface
{
    public function __construct(
        private readonly MinioClientFactory $minio,
        private readonly string $bucket,
    ) {
    }

    public function put(string $objectKey, string $body): void
    {
        $this->minio->ensureBucket($this->bucket);
        $this->minio->client()->upload($this->bucket, $objectKey, $body, ['ContentType' => 'application/octet-stream']);
    }

    public function get(string $objectKey): string
    {
        try {
            return $this->minio->client()->download($this->bucket, $objectKey)->getContentAsString();
        } catch (\AsyncAws\S3\Exception\NoSuchKeyException $e) {
            throw new BlobNotFoundException($objectKey);
        }
    }

    public function list(): iterable
    {
        $this->minio->ensureBucket($this->bucket);

        $continuationToken = null;
        do {
            $input = ['Bucket' => $this->bucket];
            if ($continuationToken !== null) {
                $input['ContinuationToken'] = $continuationToken;
            }

            $page = $this->minio->client()->listObjectsV2($input);

            foreach ($page->getContents() as $object) {
                yield new BlobObject(
                    $object->getKey() ?? '',
                    (int) ($object->getSize() ?? 0),
                    $object->getLastModified(),
                );
            }

            $continuationToken = $page->getNextContinuationToken();
        } while ($continuationToken !== null && $continuationToken !== '');
    }

    public function delete(string $objectKey): void
    {
        $this->minio->client()->deleteObject([
            'Bucket' => $this->bucket,
            'Key' => $objectKey,
        ]);
    }
}
