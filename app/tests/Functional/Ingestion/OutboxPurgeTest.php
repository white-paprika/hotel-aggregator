<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\IngestionFeature\Application\OutboxPurge;
use Symfony\Component\Uid\Uuid;

/**
 * Retention sweep: published rows older than the window are deleted; fresh
 * published rows and PENDING rows (published_at IS NULL) are never touched.
 */
final class OutboxPurgeTest extends IngestionFunctionalTestCase
{
    public function testPurgeDeletesOnlyOldPublishedRows(): void
    {
        $connection = $this->entityManager->getConnection();

        $connection->executeStatement(
            <<<'SQL'
INSERT INTO outbox_messages (id, message_type, payload, created_at, published_at) VALUES
    (:id1, 't', '{}', now() - interval '9 days', now() - interval '9 days'),
    (:id2, 't', '{}', now() - interval '2 days', now() - interval '2 days'),
    (:id3, 't', '{}', now() - interval '9 days', NULL)
SQL,
            [
                'id1' => (string) Uuid::v7(),
                'id2' => (string) Uuid::v7(),
                'id3' => (string) Uuid::v7(),
            ],
            ['id1' => 'guid', 'id2' => 'guid', 'id3' => 'guid'],
        );

        self::assertSame(3, $this->countRows('outbox_messages'));

        /** @var OutboxPurge $purge */
        $purge = static::getContainer()->get(OutboxPurge::class);

        // dry-run: reports the one old published row, deletes nothing
        self::assertSame(1, $purge->purge(7, true));
        self::assertSame(3, $this->countRows('outbox_messages'));

        // real sweep: only the old published row goes
        self::assertSame(1, $purge->purge(7, false));
        self::assertSame(2, $this->countRows('outbox_messages'));

        $remaining = $connection->executeQuery(
            'SELECT published_at IS NULL AS pending FROM outbox_messages ORDER BY created_at',
        )->fetchFirstColumn();
        self::assertSame([true, false], array_map(static fn (mixed $v): bool => (bool) $v, $remaining), 'pending + fresh published survive');
    }

    public function testPurgeDeletesAcrossMultipleBatches(): void
    {
        $connection = $this->entityManager->getConnection();

        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = (string) Uuid::v7();
        }
        foreach ($ids as $id) {
            $connection->executeStatement(
                'INSERT INTO outbox_messages (id, message_type, payload, created_at, published_at)
                 VALUES (:id, \'t\', \'{}\', now() - interval \'9 days\', now() - interval \'9 days\')',
                ['id' => $id],
                ['id' => 'guid'],
            );
        }

        self::assertSame(5, $this->countRows('outbox_messages'));

        /** @var OutboxPurge $purge */
        $purge = static::getContainer()->get(OutboxPurge::class);

        // batch size 2 forces three batches — the keyset must walk the whole
        // eligible set without re-visiting or missing rows
        self::assertSame(5, $purge->purge(7, false, 2));
        self::assertSame(0, $this->countRows('outbox_messages'));
    }
}
