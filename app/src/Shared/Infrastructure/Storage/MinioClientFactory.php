<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Storage;

use AsyncAws\SimpleS3\SimpleS3Client;

/**
 * One S3 client configuration shared by every minio-backed store (quarantine
 * today, tiered blobs in Phase B) — the A2 plan called for "one HTTP client
 * class, both buckets". MinIO resolves buckets path-style
 * (http://host/bucket/key); the AWS default is virtual-host style
 * (bucket.host) — wrong here, so path-style is forced once, in one place.
 */
final class MinioClientFactory
{
    private ?SimpleS3Client $client = null;

    /** @var array<string, true> */
    private array $readyBuckets = [];

    public function __construct(
        private readonly string $endpoint,
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $region,
    ) {
    }

    public function client(): SimpleS3Client
    {
        return $this->client ??= new SimpleS3Client([
            'endpoint' => $this->endpoint,
            'accessKeyId' => $this->accessKey,
            'accessKeySecret' => $this->secretKey,
            'region' => $this->region,
            'pathStyleEndpoint' => 'true',
        ]);
    }

    /**
     * Creates the bucket once per process (idempotent — an existing bucket
     * answers BucketAlreadyOwnedByYou and is tolerated). No ops-side init
     * service needed.
     */
    public function ensureBucket(string $bucket): void
    {
        if (isset($this->readyBuckets[$bucket])) {
            return;
        }

        try {
            $this->client()->createBucket(['Bucket' => $bucket]);
        } catch (\Throwable) {
            // already exists (or a race with a peer) — the upload below is the
            // real assertion
        }

        $this->readyBuckets[$bucket] = true;
    }
}
