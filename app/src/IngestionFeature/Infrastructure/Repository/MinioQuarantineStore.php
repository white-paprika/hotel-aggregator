<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\QuarantinedRecord;
use App\IngestionFeature\Domain\Repository\QuarantineStoreInterface;
use App\Shared\Infrastructure\Storage\MinioClientFactory;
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
 * Idempotent by the widened unique key (supplier_code, supplier_hotel_id,
 * sha256): re-quarantining the same body for the same supplier hotel after a
 * page-transaction retry is a no-op, not a crash — the pull's retry loop
 * would otherwise fail on the very record it must preserve.
 *
 * Failure semantics: any exception propagates — quarantine is a hard
 * dependency of the reject path (a record we cannot preserve must stop the
 * pull, not vanish).
 */
final class MinioQuarantineStore implements QuarantineStoreInterface
{
    public function __construct(
        private readonly MinioClientFactory $minio,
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

        $this->minio->ensureBucket($this->bucket);
        $this->minio->client()->upload($this->bucket, $objectKey, $record->body, ['ContentType' => 'application/json']);

        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
INSERT INTO raw_quarantine
    (id, supplier_code, supplier_hotel_id, reason_code, object_key, size_bytes, sha256, occurred_at)
VALUES
    (:id, :supplier_code, :supplier_hotel_id, :reason_code, :object_key, :size_bytes, :sha256, :occurred_at)
ON CONFLICT (supplier_code, supplier_hotel_id, sha256) DO NOTHING
SQL,
            [
                'id' => (string) Uuid::v7(),
                'supplier_code' => $record->supplierCode,
                'supplier_hotel_id' => $record->supplierHotelId,
                'reason_code' => $record->rejectionReason->value,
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
}
