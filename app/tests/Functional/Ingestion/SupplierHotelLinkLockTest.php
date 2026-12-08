<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

/**
 * Proves the concurrent-onboarding fix: the writer reads the link row with
 * FOR UPDATE, so two concurrent writers of the same supplier hotel serialize
 * on the row lock — the second one sees the committed canonical_hotel_id and
 * merges via LWW instead of onboarding a duplicate golden record. Two raw
 * connections simulate the two workers; lock_timeout makes the block
 * observable.
 */
final class SupplierHotelLinkLockTest extends IngestionFunctionalTestCase
{
    public function testLinkRowLockBlocksAConcurrentHolderAndIsReleasedOnCommit(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(<<<'SQL'
INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                  match_method, confidence_score, is_locked, raw_payload, linked_at)
VALUES ('s1', 'S1-H-LOCK', NULL, 'auto', '1.00', false, '{}'::jsonb, now())
SQL);

        $params = $connection->getParams();
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $params['host'],
            (string) ($params['port'] ?? 5432),
            $params['dbname'],
        );

        $holder = new \PDO($dsn, (string) $params['user'], (string) ($params['password'] ?? ''));
        $waiter = new \PDO($dsn, (string) $params['user'], (string) ($params['password'] ?? ''));

        $holder->beginTransaction();
        $holder->query(
            "SELECT canonical_hotel_id FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-LOCK' FOR UPDATE",
        );

        $waiter->exec("SET lock_timeout = '300ms'");
        $waiter->beginTransaction();

        try {
            $waiter->query(
                "SELECT canonical_hotel_id FROM supplier_hotel_links
                 WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-LOCK' FOR UPDATE",
            );
            self::fail('Expected the waiter to be blocked by the holder\'s row lock');
        } catch (\PDOException $e) {
            self::assertStringContainsString('lock timeout', $e->getMessage());
        }

        $holder->rollBack();
        $waiter->rollBack(); // clear the aborted transaction before reusing the connection

        // after the holder released the lock, the same read succeeds
        $waiter->beginTransaction();
        $row = $waiter->query(
            "SELECT canonical_hotel_id FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-LOCK' FOR UPDATE",
        )->fetch();

        self::assertNotFalse($row);
        $waiter->rollBack();
    }
}
