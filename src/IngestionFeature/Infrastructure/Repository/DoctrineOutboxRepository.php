<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Doctrine implementation: raw SQL, flush-independent.
 */
final class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function append(string $messageType, string $payload): string
    {
        $id = (string) Uuid::v7();

        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO outbox_messages (id, message_type, payload, created_at) VALUES (:id, :type, :payload, :created_at)',
            [
                'id' => $id,
                'type' => $messageType,
                'payload' => $payload,
                'created_at' => $this->clock->now(),
            ],
            [
                'id' => Types::GUID,
                'created_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $id;
    }

    public function claimLocked(int $limit): array
    {
        $rows = $this->entityManager->getConnection()->executeQuery(
            'SELECT id, payload FROM outbox_messages
             WHERE published_at IS NULL
             ORDER BY created_at ASC
             LIMIT :limit
             FOR UPDATE SKIP LOCKED',
            ['limit' => $limit],
            ['limit' => Types::INTEGER],
        )->fetchAllAssociative();

        return array_map(
            static fn (array $row): OutboxItem => new OutboxItem((string) $row['id'], (string) $row['payload']),
            $rows,
        );
    }

    public function markPublished(string $id): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE outbox_messages SET published_at = :published_at WHERE id = :id',
            [
                'id' => $id,
                'published_at' => $this->clock->now(),
            ],
            [
                'id' => Types::GUID,
                'published_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }
}
