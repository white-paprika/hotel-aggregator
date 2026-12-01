<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\QuarantinedRecord;
use App\IngestionFeature\Domain\Repository\QuarantineStoreInterface;
use AsyncAws\SimpleS3\SimpleS3Client;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Quarantine sink: the full body as a content-addressed, immutable object in
 * minio (bucket `ingestion-quarantine`), plus a slim index row in
 * `raw_quarantine` for querying and reconciliation. The body never enters
 * Postgres.
 *
 * Failure semantics: any exception propagates — quarantine is a hard
 * dependency of the reject path (a record we cannot preserve must stop the
 * pull, not vanish).
 */
final class MinioQuarantineStore implements QuarantineStoreInterface
{
    private ?SimpleS3Client $client = null;
    private bool $bucketReady = false;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $region,
        private readonly string $bucket,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function record(QuarantinedRecord $record): void
    {
        $occurredAt = $this->clock->now();
        $objectKey = sprintf(
            '%s/%s/%s.json',
            $record->supplierCode,
            $occurredAt->format('Ymd'),
            $record->sha256,
        );

        $this->ensureBucket();
        $this->s3()->upload($this->bucket, $objectKey, $record->body, ['ContentType' => 'application/json']);

        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
INSERT INTO raw_quarantine
    (id, supplier_code, supplier_hotel_id, reason_code, object_key, size_bytes, sha256, occurred_at)
VALUES
    (:id, :supplier_code, :supplier_hotel_id, :reason_code, :object_key, :size_bytes, :sha256, :occurred_at)
SQL,
            [
                'id' => (string) Uuid::v7(),
                'supplier_code' => $record->supplierCode,
                'supplier_hotel_id' => $record->supplierHotelId,
                'reason_code' => $record->reasonCode,
                'object_key' => $objectKey,
                'size_bytes' => $record->sizeBytes,
                'sha256' => $record->sha256,
                'occurred_at' => $occurredAt,
            ],
            [
                'id' => Types::GUID,
                'supplier_code' => Types::STRING,
                'supplier_hotel_id' => Types::STRING,
                'reason_code' => Types::STRING,
                'object_key' => Types::STRING,
                'size_bytes' => Types::BIGINT,
                'sha256' => Types::STRING,
                'occurred_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }

    /**
     * Creates the bucket once per process (idempotent — an existing bucket
     * answers BucketAlreadyOwnedByYou and is tolerated). No ops-side init
     * service needed.
     */
    private function ensureBucket(): void
    {
        if ($this->bucketReady) {
            return;
        }

        try {
            $this->s3()->createBucket(['Bucket' => $this->bucket]);
        } catch (\Throwable) {
            // already exists (or a race with a peer) — the upload below is the
            // real assertion
        }

        $this->bucketReady = true;
    }

    private function s3(): SimpleS3Client
    {
        return $this->client ??= new SimpleS3Client([
            'endpoint' => $this->endpoint,
            'accessKeyId' => $this->accessKey,
            'accessKeySecret' => $this->secretKey,
            'region' => $this->region,
            // MinIO resolves buckets path-style (http://host/bucket/key); the
            // AWS default is virtual-host style (bucket.host) — wrong here.
            'pathStyleEndpoint' => 'true',
        ]);
    }
}
