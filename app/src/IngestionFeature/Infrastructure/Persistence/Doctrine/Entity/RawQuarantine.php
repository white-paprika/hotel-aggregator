<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Slim index over rejected supplier records. The full body lives as a
 * content-addressed object in minio (object_key + sha256); this row is the
 * query/reconciliation surface. `resolved_at` marks the lifecycle transition
 * after the supplier fixed the record and a re-pull succeeded.
 *
 * Idempotency: the unique key is the supplier record identity + content hash —
 * re-quarantining the SAME body for the SAME supplier hotel dedupes (the
 * store's ON CONFLICT DO NOTHING), while a changed-but-still-violating body
 * or a byte-identical body from ANOTHER supplier both keep their own row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'raw_quarantine')]
#[ORM\UniqueConstraint(name: 'uniq_raw_quarantine_record', columns: ['supplier_code', 'supplier_hotel_id', 'sha256'])]
#[ORM\Index(name: 'idx_raw_quarantine_unresolved', columns: ['supplier_code', 'supplier_hotel_id'], options: ['where' => 'resolved_at IS NULL'])]
class RawQuarantine
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: Types::GUID)]
    private string $id;

    #[ORM\Column(name: 'supplier_code', length: 8)]
    private string $supplierCode;

    #[ORM\Column(name: 'supplier_hotel_id', length: 64)]
    private string $supplierHotelId;

    #[ORM\Column(name: 'reason_code', length: 32)]
    private string $reasonCode;

    #[ORM\Column(name: 'object_key', length: 255)]
    private string $objectKey;

    #[ORM\Column(name: 'size_bytes', type: Types::BIGINT)]
    private string $sizeBytes;

    #[ORM\Column(name: 'sha256', length: 64)]
    private string $sha256;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $occurredAt;

    #[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $resolvedAt = null;

    public function __construct(
        string $id,
        string $supplierCode,
        string $supplierHotelId,
        string $reasonCode,
        string $objectKey,
        string $sizeBytes,
        string $sha256,
        \DateTimeInterface $occurredAt,
    ) {
        $this->id = $id;
        $this->supplierCode = $supplierCode;
        $this->supplierHotelId = $supplierHotelId;
        $this->reasonCode = $reasonCode;
        $this->objectKey = $objectKey;
        $this->sizeBytes = $sizeBytes;
        $this->sha256 = $sha256;
        $this->occurredAt = $occurredAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSupplierCode(): string
    {
        return $this->supplierCode;
    }

    public function getSupplierHotelId(): string
    {
        return $this->supplierHotelId;
    }

    public function getReasonCode(): string
    {
        return $this->reasonCode;
    }

    public function getObjectKey(): string
    {
        return $this->objectKey;
    }

    public function getSizeBytes(): string
    {
        return $this->sizeBytes;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getOccurredAt(): \DateTimeInterface
    {
        return $this->occurredAt;
    }

    public function getResolvedAt(): ?\DateTimeInterface
    {
        return $this->resolvedAt;
    }
}
