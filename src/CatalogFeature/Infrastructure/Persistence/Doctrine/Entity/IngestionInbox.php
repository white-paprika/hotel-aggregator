<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Dedupe inbox: unique message_id proves exactly-once processing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ingestion_inbox')]
class IngestionInbox
{
    #[ORM\Id]
    #[ORM\Column(name: 'message_id', type: Types::GUID)]
    private string $messageId;

    #[ORM\Column(name: 'consumed_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeInterface $consumedAt;

    public function __construct(string $messageId, \DateTimeInterface $consumedAt)
    {
        $this->messageId = $messageId;
        $this->consumedAt = $consumedAt;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getConsumedAt(): \DateTimeInterface
    {
        return $this->consumedAt;
    }
}
