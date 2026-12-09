<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use App\Shared\Infrastructure\Persistence\Doctrine\DbRow;
use Symfony\Component\Clock\ClockInterface;

/**
 * Removes published outbox rows older than the retention window. The outbox
 * is a transport staging area, not an audit store — published rows serve no
 * purpose after the window and would otherwise grow unboundedly (payload
 * TEXT, multi-KiB each at S1 scale). Pending (unpublished) and leased rows
 * are never touched.
 *
 * Deletion is KEYSET-BATCHED: millions of rows must not die in one
 * transaction (WAL churn, lock contention with the relay's claims, a
 * monster vacuum). Each batch selects a bounded slice of the
 * `(published_at, id)` order — the partial composite index
 * `idx_outbox_published_at` makes the probe cheap — deletes it in its own
 * auto-committed transaction, and resumes AFTER the last deleted tuple, so
 * the sweep is linear in the eligible rows, never O(n²).
 */
final class OutboxPurge
{
    private const DEFAULT_BATCH_SIZE = 5000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Returns the number of rows deleted, or the number that WOULD be deleted
     * under $dryRun.
     */
    public function purge(int $olderThanDays, bool $dryRun = false, int $batchSize = self::DEFAULT_BATCH_SIZE): int
    {
        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $olderThanDays));
        $connection = $this->entityManager->getConnection();

        $params = ['cutoff' => $cutoff];
        $types = ['cutoff' => Types::DATETIMETZ_IMMUTABLE];

        if ($dryRun) {
            return DbRow::scalarToInt(
                $connection->executeQuery(
                    'SELECT COUNT(*) FROM outbox_messages WHERE published_at IS NOT NULL AND published_at < :cutoff',
                    $params,
                    $types,
                )->fetchOne(),
                'outbox purge dry-run count',
            );
        }

        $deleted = 0;
        $keysetClause = '';
        $params = ['cutoff' => $cutoff];
        $types = ['cutoff' => Types::DATETIMETZ_IMMUTABLE];

        while (true) {
            $rows = $connection->executeQuery(
                sprintf(
                    <<<'SQL'
SELECT id, published_at FROM outbox_messages
WHERE published_at IS NOT NULL AND published_at < :cutoff%s
ORDER BY published_at, id
LIMIT :batch
SQL,
                    $keysetClause,
                ),
                $params + ['batch' => $batchSize],
                $types + ['batch' => Types::INTEGER],
            )->fetchAllAssociative();

            if ($rows === []) {
                break;
            }

            $ids = array_column($rows, 'id');

            $deleted += (int) $connection->executeStatement(
                'DELETE FROM outbox_messages WHERE id IN (:ids)',
                ['ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            );

            $last = $rows[count($rows) - 1];

            $keysetClause = ' AND (published_at, id) > (:last_published_at, :last_id)';
            $params['last_published_at'] = new \DateTimeImmutable(DbRow::string($last, 'published_at', 'outbox_messages')); // pdo returns timestamptz as string
            $params['last_id'] = DbRow::string($last, 'id', 'outbox_messages');
            $types['last_published_at'] = Types::DATETIMETZ_IMMUTABLE;
            $types['last_id'] = Types::GUID;
        }

        return $deleted;
    }
}
