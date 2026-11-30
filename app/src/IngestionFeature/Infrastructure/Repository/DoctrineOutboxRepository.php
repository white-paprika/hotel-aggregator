<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Infrastructure\Persistence\Doctrine\BatchInsertBuilder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Doctrine implementation: raw SQL, flush-independent.
 */
final class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    /** Single source of truth for the batch column order (upsertLww style). */
    private const COLUMNS = ['id', 'message_type', 'payload', 'created_at'];

    /** @var array<string, mixed> */
    private const TYPES = [
        'id' => Types::GUID,
        'message_type' => Types::STRING,
        'payload' => Types::STRING,
        'created_at' => Types::DATETIMETZ_IMMUTABLE,
    ];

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
                'type' => Types::STRING,
                'payload' => Types::STRING,
                'created_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $id;
    }

    public function appendMany(string $messageType, array $payloads): void
    {
        $batch = new BatchInsertBuilder(self::COLUMNS, self::TYPES);

        foreach ($payloads as $payload) {
            $batch->addRow([
                'id' => (string) Uuid::v7(),
                'message_type' => $messageType,
                'payload' => $payload,
                'created_at' => $this->clock->now(),
            ]);
        }

        if ($batch->isEmpty()) {
            return;
        }

        $values = $batch->values();

        $this->entityManager->getConnection()->executeStatement(
            sprintf(
                'INSERT INTO outbox_messages (%s) VALUES %s',
                implode(', ', $batch->columns()),
                $values->sql,
            ),
            $values->params,
            $values->types,
        );
    }

    public function claimLocked(int $limit, int $claimExpirySeconds): ClaimedBatch
    {
        $connection = $this->entityManager->getConnection();

        $rows = $connection->executeQuery(
            <<<'SQL'
SELECT id, payload, (claimed_at IS NOT NULL) AS expired FROM outbox_messages
WHERE published_at IS NULL
  AND (claimed_at IS NULL OR claimed_at < now() - :expiry * interval '1 second')
ORDER BY created_at ASC
LIMIT :limit
FOR UPDATE SKIP LOCKED
SQL,
            [
                'limit' => $limit,
                'expiry' => $claimExpirySeconds,
            ],
            [
                'limit' => Types::INTEGER,
                'expiry' => Types::INTEGER,
            ],
        )->fetchAllAssociative();

        if ($rows === []) {
            return new ClaimedBatch([], 0);
        }

        $ids = [];
        $items = [];
        $reclaimed = 0;

        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $payload = $row['payload'] ?? null;
            $expired = $row['expired'] ?? null;

            if (!is_string($id) || !is_string($payload) || !is_bool($expired)) {
                throw new \LogicException('outbox_messages returned an unexpected row shape.');
            }

            $ids[] = $id;
            $items[] = new OutboxItem($id, $payload);
            $reclaimed += $expired ? 1 : 0;
        }

        $connection->executeStatement(
            'UPDATE outbox_messages SET claimed_at = now() WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        return new ClaimedBatch($items, $reclaimed);
    }

    public function markPublished(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE outbox_messages SET published_at = :published_at WHERE id IN (:ids)',
            [
                'ids' => $ids,
                'published_at' => $this->clock->now(),
            ],
            [
                'ids' => ArrayParameterType::STRING,
                'published_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }

    public function renewClaim(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE outbox_messages SET claimed_at = now() WHERE id IN (:ids) AND published_at IS NULL',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
    }
}
