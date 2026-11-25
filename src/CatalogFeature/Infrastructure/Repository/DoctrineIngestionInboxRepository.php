<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\CatalogFeature\Domain\Repository\InboxClaimResult;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Doctrine implementation of the dedupe inbox. `ON CONFLICT DO NOTHING` keeps
 * the gate atomic without aborting the surrounding transaction.
 */
final class DoctrineIngestionInboxRepository implements IngestionInboxRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function claim(string $messageId): InboxClaimResult
    {
        $affected = $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO ingestion_inbox (message_id, consumed_at) VALUES (:message_id, :consumed_at)
             ON CONFLICT DO NOTHING',
            [
                'message_id' => $messageId,
                'consumed_at' => $this->clock->now(),
            ],
            [
                'message_id' => Types::GUID,
                'consumed_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $affected > 0 ? InboxClaimResult::Claimed : InboxClaimResult::AlreadyClaimed;
    }
}
