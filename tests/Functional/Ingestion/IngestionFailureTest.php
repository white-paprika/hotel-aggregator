<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;

/**
 * A domain/data failure is terminal: recorded durably (with the machine-readable
 * kind), acked, never retried, and never in the Messenger `failed` queue. A
 * later successful write for the same hotel resolves the open failure (C1).
 */
final class IngestionFailureTest extends IngestionFunctionalTestCase
{
    public function testInvalidDataIsRecordedDurablyAndAcked(): void
    {
        $handler = $this->handler();
        $this->seedLink('S1-H-000077');

        $event = $this->event('S1-H-000077', '2026-01-01T00:10:03Z', starRating: 99);

        $handler($event); // must not throw — terminal failure is recorded and acked

        // Redelivery after the committed terminal outcome (ack loss): the gate
        // dedupes the failure record too — exactly-once, no duplicate rows.
        $handler($event);

        // The structural contract: a terminal failure survives with EXACTLY the
        // dedupe gate + the failure record — no canonical row, no link mutation.
        self::assertSame(0, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('ingestion_inbox'));      // processed exactly once
        self::assertSame(1, $this->countRows('ingestion_failures'));   // durable terminal record

        $row = $this->entityManager->getConnection()->executeQuery(
            'SELECT message_id, supplier_code, supplier_hotel_id, failure_kind, failure_reason, resolved_at
             FROM ingestion_failures',
        )->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame($event->messageId, $row['message_id']);
        self::assertSame('s1', $row['supplier_code']);
        self::assertSame('S1-H-000077', $row['supplier_hotel_id']);
        self::assertSame('invalid_data', $row['failure_kind']);
        self::assertStringContainsString('Star rating', $row['failure_reason']);
        self::assertNull($row['resolved_at']);
    }

    public function testSuccessfulWriteResolvesTheOpenFailure(): void
    {
        $handler = $this->handler();
        $this->seedLink('S1-H-000078');

        $handler($this->event('S1-H-000078', '2026-01-01T00:10:03Z', starRating: 99));
        self::assertSame(1, $this->countRows('ingestion_failures'));

        // supplier fixed the data → a fresh event succeeds in the same tx as
        // markResolved: the open failure is resolved, not deleted.
        $handler($this->event('S1-H-000078', '2026-01-01T00:11:03Z', starRating: 4));

        self::assertSame(1, $this->countRows('ingestion_failures'));
        self::assertSame(1, $this->countRows('canonical_hotels'));

        $resolvedAt = $this->entityManager->getConnection()->executeQuery(
            'SELECT resolved_at FROM ingestion_failures WHERE supplier_hotel_id = :id',
            ['id' => 'S1-H-000078'],
        )->fetchOne();

        self::assertNotFalse($resolvedAt);
        self::assertNotNull($resolvedAt);
    }

    private function handler(): NormalizedHotelEventHandler
    {
        /** @var NormalizedHotelEventHandler $handler */
        $handler = static::getContainer()->get(NormalizedHotelEventHandler::class);

        return $handler;
    }

    private function seedLink(string $supplierHotelId): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                  match_method, confidence_score, is_locked, raw_payload, linked_at)
VALUES ('s1', :id, NULL, 'auto', '1.00', false, '{}'::jsonb, now())
SQL, ['id' => $supplierHotelId]);
    }
}
