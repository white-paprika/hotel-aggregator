<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Transactional outbox row: written in the same DB transaction as the raw
 * snapshot; published to RabbitMQ by the relay (at-least-once).
 */
#[ORM\Entity]
#[ORM\Table(name: 'outbox_messages')]
#[ORM\Index(name: 'idx_outbox_published_at', columns: ['published_at', 'id'], options: ['where' => 'published_at IS NOT NULL'])]
class OutboxMessage
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: Types::GUID)]
    private string $id;

    #[ORM\Column(name: 'message_type', length: 255)]
    private string $messageType;

    #[ORM\Column(type: Types::TEXT)]
    private string $payload;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(name: 'published_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $publishedAt = null;

    #[ORM\Column(name: 'claimed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeInterface $claimedAt = null;

    public function __construct(
        string $id,
        string $messageType,
        string $payload,
        \DateTimeInterface $createdAt,
    ) {
        $this->id = $id;
        $this->messageType = $messageType;
        $this->payload = $payload;
        $this->createdAt = $createdAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getMessageType(): string
    {
        return $this->messageType;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getPublishedAt(): ?\DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getClaimedAt(): ?\DateTimeInterface
    {
        return $this->claimedAt;
    }
}
