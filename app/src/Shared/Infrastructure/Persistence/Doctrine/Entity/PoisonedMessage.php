<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Durable dead-letter quarantine for messages whose body could not be decoded.
 * Append-only: written by {@see \App\Shared\Infrastructure\Messenger\PoisonedMessageQuarantine},
 * inspected by a human. The messenger row itself is acked/deleted — this row keeps the raw body.
 */
#[ORM\Entity]
#[ORM\Table(name: 'poisoned_messages')]
#[ORM\Index(name: 'idx_poisoned_messages_body_hash', columns: ['body_hash'])]
class PoisonedMessage
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: Types::GUID)]
    private string $id;

    #[ORM\Column(name: 'body_hash', length: 32)]
    private string $bodyHash;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(type: Types::TEXT)]
    private string $headers;

    #[ORM\Column(name: 'failure_reason', type: Types::TEXT)]
    private string $failureReason;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $occurredAt;

    public function __construct(
        string $id,
        string $bodyHash,
        string $body,
        string $headers,
        string $failureReason,
        \DateTimeInterface $occurredAt,
    ) {
        $this->id = $id;
        $this->bodyHash = $bodyHash;
        $this->body = $body;
        $this->headers = $headers;
        $this->failureReason = $failureReason;
        $this->occurredAt = $occurredAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getBodyHash(): string
    {
        return $this->bodyHash;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getHeaders(): string
    {
        return $this->headers;
    }

    public function getFailureReason(): string
    {
        return $this->failureReason;
    }

    public function getOccurredAt(): \DateTimeInterface
    {
        return $this->occurredAt;
    }
}
