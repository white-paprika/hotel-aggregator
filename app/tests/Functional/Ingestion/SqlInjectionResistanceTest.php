<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;

/**
 * Proof, not inspection: hostile text that flows through the write path must
 * be stored verbatim — never executed. The pipeline binds every value as a
 * prepared-statement parameter, so an injection string in hotel data can only
 * ever be data.
 */
final class SqlInjectionResistanceTest extends IngestionFunctionalTestCase
{
    private const PAYLOAD_NAME = "Nice Hotel'; DROP TABLE canonical_hotels; --";
    private const PAYLOAD_CITY = "x' OR '1'='1";

    public function testHostilePayloadIsStoredVerbatimAndSchemaSurvives(): void
    {
        $writer = static::getContainer()->get(CanonicalHotelWriter::class);
        $this->seedLink('S1-H-999001');

        $writer->write($this->hostileEvent('S1-H-999001', '2026-01-01T00:10:00Z'));

        // The schema is intact and exactly one row landed (no extra rows from
        // the OR-injection, no dropped table).
        self::assertSame(1, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('supplier_hotel_links'));

        $row = $this->entityManager->getConnection()->executeQuery(
            'SELECT name, city, description FROM canonical_hotels',
        )->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(self::PAYLOAD_NAME, $row['name']);
        self::assertSame(self::PAYLOAD_CITY, $row['city']);
        self::assertSame("DROP TABLE canonical_room_types; --", $row['description']);
    }

    public function testHostileRawPayloadIsStoredVerbatimInTheLinkTable(): void
    {
        $writer = static::getContainer()->get(CanonicalHotelWriter::class);

        $payload = ['name' => "'; DROP TABLE supplier_hotel_links; --", 'rooms' => []];

        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                              match_method, confidence_score, is_locked, raw_payload, linked_at)
             VALUES (:code, :id, NULL, \'auto\', \'1.00\', false, :payload, now())',
            [
                'code' => 's1',
                'id' => 'S1-H-999002',
                'payload' => $payload,
            ],
            [
                'code' => \Doctrine\DBAL\Types\Types::STRING,
                'id' => \Doctrine\DBAL\Types\Types::STRING,
                'payload' => 'jsonb',
            ],
        );

        $writer->write($this->hostileEvent('S1-H-999002', '2026-01-01T00:11:00Z'));

        self::assertSame(1, $this->countRows('supplier_hotel_links'));

        $stored = $this->entityManager->getConnection()->executeQuery(
            "SELECT raw_payload FROM supplier_hotel_links WHERE supplier_hotel_id = 'S1-H-999002'",
        )->fetchOne();

        self::assertNotFalse($stored);
        self::assertSame($payload, json_decode($stored, true, 512, JSON_THROW_ON_ERROR));
    }

    private function hostileEvent(string $supplierHotelId, string $updatedAt): NormalizedHotelEvent
    {
        return new NormalizedHotelEvent(
            messageId: (string) \Symfony\Component\Uid\Uuid::v7(),
            schemaVersion: NormalizedHotelEvent::SCHEMA_VERSION,
            supplierCode: 's1',
            supplierHotelId: $supplierHotelId,
            updatedAt: new \DateTimeImmutable($updatedAt),
            name: self::PAYLOAD_NAME,
            city: self::PAYLOAD_CITY,
            address: "1 Test Street'; TRUNCATE ingestion_inbox; --",
            latitude: '55.7',
            longitude: '37.6',
            starRating: 4,
            description: 'DROP TABLE canonical_room_types; --',
            checkInTime: '14:00',
            checkOutTime: '12:00',
            photos: [],
        );
    }
}
