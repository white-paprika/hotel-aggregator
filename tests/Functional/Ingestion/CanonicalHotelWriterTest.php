<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ingestion;

use App\CatalogFeature\Application\CanonicalHotelWriter;

final class CanonicalHotelWriterTest extends IngestionFunctionalTestCase
{
    public function testWriteIsIdempotent(): void
    {
        $writer = static::getContainer()->get(CanonicalHotelWriter::class);
        $this->seedLink('S1-H-000042');
        $event = $this->event('S1-H-000042', '2026-01-01T00:10:03Z');

        $writer->write($event);
        $writer->write($event); // redelivery → dedupe gate

        self::assertSame(1, $this->countRows('canonical_hotels'));
        self::assertSame(1, $this->countRows('supplier_hotel_links'));
        self::assertSame(1, $this->countRows('ingestion_inbox'));

        $link = $this->entityManager->getConnection()->executeQuery(
            "SELECT canonical_hotel_id, match_method, is_locked FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000042'",
        )->fetchAssociative();

        self::assertNotFalse($link);
        self::assertNotNull($link['canonical_hotel_id']);
        self::assertSame('auto', $link['match_method']);
        self::assertFalse($link['is_locked']);
    }

    public function testStaleEventDoesNotClobberNewerSnapshot(): void
    {
        $writer = static::getContainer()->get(CanonicalHotelWriter::class);
        $this->seedLink('S1-H-000043');

        $newer = $this->event('S1-H-000043', '2026-01-01T00:11:00Z', name: 'Fresh Name');
        $stale = $this->event('S1-H-000043', '2026-01-01T00:10:00Z', name: 'Old Name');

        $writer->write($newer); // onboard with the fresh snapshot
        $writer->write($stale); // same hotel, older updated_at → must not apply

        $name = $this->entityManager->getConnection()->executeQuery(
            "SELECT name FROM canonical_hotels c
             JOIN supplier_hotel_links l ON l.canonical_hotel_id = c.id
             WHERE l.supplier_code = 's1' AND l.supplier_hotel_id = 'S1-H-000043'",
        )->fetchOne();

        self::assertSame('Fresh Name', $name);
    }

    public function testSeedLinkResolvesToSeededCanonicalHotel(): void
    {
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
INSERT INTO canonical_hotels (id, name, city, address, normalized_address, latitude, longitude,
                              star_rating, description, check_in_time, check_out_time, photos,
                              primary_supplier_code, updated_at)
VALUES (1, 'Seeded Hotel', 'Moscow', NULL, NULL, '55.7', '37.6', 4, NULL, NULL, NULL, '[]'::jsonb,
        's1', '2026-01-01T00:00:00+00:00')
SQL);
        $this->entityManager->getConnection()->executeStatement(<<<'SQL'
INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                  match_method, confidence_score, is_locked, raw_payload, linked_at)
VALUES ('s1', 'S1-H-000001', 1, 'seed', 1.0, true, '{}'::jsonb, '2026-01-01T00:00:00+00:00')
SQL);

        $writer = static::getContainer()->get(CanonicalHotelWriter::class);
        $writer->write($this->event('S1-H-000001', '2026-01-01T00:10:00Z', name: 'Updated Via Pull'));

        // The seeded link (match_method=seed, locked) was reused, not replaced.
        $link = $this->entityManager->getConnection()->executeQuery(
            "SELECT canonical_hotel_id, match_method, is_locked FROM supplier_hotel_links
             WHERE supplier_code = 's1' AND supplier_hotel_id = 'S1-H-000001'",
        )->fetchAssociative();

        self::assertNotFalse($link);
        self::assertSame(1, (int) $link['canonical_hotel_id']);
        self::assertSame('seed', $link['match_method']);
        self::assertTrue((bool) $link['is_locked']);
        self::assertSame(1, $this->countRows('canonical_hotels'));
    }
}
