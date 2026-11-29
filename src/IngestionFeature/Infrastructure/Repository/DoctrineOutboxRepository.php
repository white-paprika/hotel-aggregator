<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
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

    public function appendMany(string $messageType, array $payloads): void
    {
        if ($payloads === []) {
            return;
        }

        $tuples = [];
        $params = [];
        $types = [];

        foreach (array_values($payloads) as $i => $payload) {
            $tuples[] = sprintf('(:id_%1$d, :type_%1$d, :payload_%1$d, :created_%1$d)', $i);

            $params += [
                'id_' . $i => (string) Uuid::v7(),
                'type_' . $i => $messageType,
                'payload_' . $i => $payload,
                'created_' . $i => $this->clock->now(),
            ];
            $types += [
                'id_' . $i => Types::GUID,
                'created_' . $i => Types::DATETIMETZ_IMMUTABLE,
            ];
        }

        $this->entityManager->getConnection()->executeStatement(
            sprintf(
                'INSERT INTO outbox_messages (id, message_type, payload, created_at) VALUES %s',
                implode(', ', $tuples),
            ),
            $params,
            $types,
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

        $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);

        $connection->executeStatement(
            'UPDATE outbox_messages SET claimed_at = now() WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        $items = array_map(
            static fn (array $row): OutboxItem => new OutboxItem((string) $row['id'], (string) $row['payload']),
            $rows,
        );

        $reclaimed = count(array_filter(
            $rows,
            static fn (array $row): bool => (bool) $row['expired'],
        ));

        return new ClaimedBatch($items, $reclaimed);
    }

    public function markPublished(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->entityManager->getConnection()->executeStatement(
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
