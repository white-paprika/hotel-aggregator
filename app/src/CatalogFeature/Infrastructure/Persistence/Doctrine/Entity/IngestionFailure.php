<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Durable record of an event that violated a canonical invariant (domain/data
 * failure). Terminal: never retried, never in the Messenger `failed` queue —
 * the queue separation IS the classification (`failed` = transient only).
 * `failure_kind` is the machine-readable TerminalReason; `resolved_at` marks
 * the lifecycle transition when a later successful write made it obsolete.
 * `event_updated_at` is the FAILING event's supplier timestamp — resolution
 * compares supplier time to supplier time (occurred_at is wall clock and
 * cannot be compared with it).
 */
#[ORM\Entity]
#[ORM\Table(name: 'ingestion_failures')]
#[ORM\Index(name: 'idx_ingestion_failures_supplier', columns: ['supplier_code', 'supplier_hotel_id'])]
#[ORM\Index(name: 'idx_ingestion_failures_unresolved', columns: ['supplier_code', 'supplier_hotel_id'], options: ['where' => 'resolved_at IS NULL'])]
class IngestionFailure
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: Types::GUID)]
    private string $id;

    #[ORM\Column(name: 'message_id', type: Types::GUID)]
    private string $messageId;

    #[ORM\Column(name: 'supplier_code', length: 8)]
    private string $supplierCode;

    #[ORM\Column(name: 'supplier_hotel_id', length: 64)]
    private string $supplierHotelId;

    #[ORM\Column(name: 'failure_kind', length: 32)]
    private string $failureKind;

    #[ORM\Column(name: 'failure_reason', type: Types::TEXT)]
    private string $failureReason;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $occurredAt;

    #[ORM\Column(name: 'event_updated_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $eventUpdatedAt = null;

    #[ORM\Column(name: 'resolved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $resolvedAt = null;

    public function __construct(
        string $id,
        string $messageId,
        string $supplierCode,
        string $supplierHotelId,
        string $failureKind,
        string $failureReason,
        \DateTimeInterface $occurredAt,
        ?\DateTimeInterface $eventUpdatedAt = null,
    ) {
        $this->id = $id;
        $this->messageId = $messageId;
        $this->supplierCode = $supplierCode;
        $this->supplierHotelId = $supplierHotelId;
        $this->failureKind = $failureKind;
        $this->failureReason = $failureReason;
        $this->occurredAt = $occurredAt;
        $this->eventUpdatedAt = $eventUpdatedAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getSupplierCode(): string
    {
        return $this->supplierCode;
    }

    public function getSupplierHotelId(): string
    {
        return $this->supplierHotelId;
    }

    public function getFailureKind(): string
    {
        return $this->failureKind;
    }

    public function getFailureReason(): string
    {
        return $this->failureReason;
    }

    public function getOccurredAt(): \DateTimeInterface
    {
        return $this->occurredAt;
    }

    public function getEventUpdatedAt(): ?\DateTimeInterface
    {
        return $this->eventUpdatedAt;
    }

    public function getResolvedAt(): ?\DateTimeInterface
    {
        return $this->resolvedAt;
    }
}
