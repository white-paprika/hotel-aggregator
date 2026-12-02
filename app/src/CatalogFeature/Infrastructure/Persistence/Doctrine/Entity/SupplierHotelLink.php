<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The supplier↔canonical provenance bridge (persistence model).
 */
#[ORM\Entity]
#[ORM\Table(name: 'supplier_hotel_links')]
#[ORM\Index(name: 'idx_supplier_hotel_links_canonical', columns: ['canonical_hotel_id'])]
class SupplierHotelLink
{
    #[ORM\Id]
    #[ORM\Column(name: 'supplier_code', length: 8)]
    private string $supplierCode;

    #[ORM\Id]
    #[ORM\Column(name: 'supplier_hotel_id', length: 64)]
    private string $supplierHotelId;

    #[ORM\Column(name: 'canonical_hotel_id', type: Types::BIGINT, nullable: true)]
    private ?int $canonicalHotelId = null;

    #[ORM\Column(name: 'match_method', length: 16)]
    private string $matchMethod = 'auto';

    #[ORM\Column(name: 'confidence_score', type: Types::DECIMAL, precision: 3, scale: 2)]
    private string $confidenceScore = '1.00';

    #[ORM\Column(name: 'is_locked', type: Types::BOOLEAN)]
    private bool $isLocked = false;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'raw_payload', type: 'jsonb', nullable: true)]
    private ?array $rawPayload = [];

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'raw_payload_ref', type: 'jsonb', nullable: true)]
    private ?array $rawPayloadRef = null;

    #[ORM\Column(name: 'linked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $linkedAt = null;

    public function __construct(string $supplierCode, string $supplierHotelId)
    {
        $this->supplierCode = $supplierCode;
        $this->supplierHotelId = $supplierHotelId;
    }

    public function getSupplierCode(): string
    {
        return $this->supplierCode;
    }

    public function getSupplierHotelId(): string
    {
        return $this->supplierHotelId;
    }

    public function getCanonicalHotelId(): ?int
    {
        return $this->canonicalHotelId;
    }

    public function setCanonicalHotelId(?int $canonicalHotelId): void
    {
        $this->canonicalHotelId = $canonicalHotelId;
    }

    public function getMatchMethod(): string
    {
        return $this->matchMethod;
    }

    public function setMatchMethod(string $matchMethod): void
    {
        $this->matchMethod = $matchMethod;
    }

    public function getConfidenceScore(): string
    {
        return $this->confidenceScore;
    }

    public function setConfidenceScore(string $confidenceScore): void
    {
        $this->confidenceScore = $confidenceScore;
    }

    public function isLocked(): bool
    {
        return $this->isLocked;
    }

    public function setIsLocked(bool $isLocked): void
    {
        $this->isLocked = $isLocked;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRawPayload(): ?array
    {
        return $this->rawPayload;
    }

    /**
     * @param array<string, mixed>|null $rawPayload
     */
    public function setRawPayload(?array $rawPayload): void
    {
        $this->rawPayload = $rawPayload;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRawPayloadRef(): ?array
    {
        return $this->rawPayloadRef;
    }

    /**
     * @param array<string, mixed>|null $rawPayloadRef
     */
    public function setRawPayloadRef(?array $rawPayloadRef): void
    {
        $this->rawPayloadRef = $rawPayloadRef;
    }

    public function getLinkedAt(): ?\DateTimeInterface
    {
        return $this->linkedAt;
    }

    public function setLinkedAt(?\DateTimeInterface $linkedAt): void
    {
        $this->linkedAt = $linkedAt;
    }
}
