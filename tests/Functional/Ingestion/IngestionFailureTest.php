<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\Application\MessageHandler\NormalizedHotelEventHandler;

/**
 * A domain/data failure is terminal: recorded durably (with the reason), acked,
 * never retried, and never in the Messenger `failed` queue.
 */
final class IngestionFailureTest extends IngestionFunctionalTestCase
{
    public function testInvalidDataIsRecordedDurablyAndAcked(): void
    {
        /** @var NormalizedHotelEventHandler $handler */
        $handler = static::getContainer()->get(NormalizedHotelEventHandler::class);

        $event = $this->event('S1-H-000077', '2026-01-01T00:10:03Z', starRating: 99);

        $handler($event); // must not throw — terminal failure is recorded and acked

        // Redelivery after the committed terminal outcome (ack loss): the gate
        // dedupes the failure record too — exactly-once, no duplicate rows.
        $handler($event);

        // The structural contract: a terminal failure survives with EXACTLY the
        // dedupe gate + the failure record — no canonical row, no link mutation.
        self::assertSame(0, $this->countRows('canonical_hotels'));
        self::assertSame(0, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('ingestion_inbox'));      // processed exactly once
        self::assertSame(1, $this->countRows('ingestion_failures'));   // durable terminal record

        $row = $this->entityManager->getConnection()->executeQuery(
            'SELECT message_id, supplier_code, supplier_hotel_id, failure_reason FROM ingestion_failures',
        )->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame($event->messageId, $row['message_id']);
        self::assertSame('s1', $row['supplier_code']);
        self::assertSame('S1-H-000077', $row['supplier_hotel_id']);
        self::assertStringContainsString('Star rating', $row['failure_reason']);
    }
}
