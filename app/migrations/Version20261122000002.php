<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 seed: the fixed canonical room-type vocabulary, the supplier-declared
 * 4×3 room-type mapping, and the demo cross-supplier hotel link (deterministic
 * fixture ids: S1-H-000001 / S2-H-00001 are "Hotel 1 Moscow" / "Ibis Moscow").
 */
final class Version20261122000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 2 seed: room-type vocabulary + demo cross-supplier hotel link';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
INSERT INTO canonical_room_types (id, name) VALUES
    (1, 'standard'),
    (2, 'superior'),
    (3, 'deluxe'),
    (4, 'family')
SQL);

        $this->addSql(<<<'SQL'
INSERT INTO supplier_room_type_links (supplier_code, supplier_room_type_name, canonical_room_type_id) VALUES
    ('s1', 'Standard Double', 1),
    ('s1', 'Superior Twin', 2),
    ('s1', 'Deluxe King', 3),
    ('s1', 'Family Suite', 4),
    ('s2', 'Standard Twin', 1),
    ('s2', 'Superior King', 2),
    ('s2', 'Deluxe Suite', 3),
    ('s2', 'Family Room', 4),
    ('s3', 'Classic Room', 1),
    ('s3', 'Executive Room', 2),
    ('s3', 'Junior Suite', 3),
    ('s3', 'Presidential Suite', 4)
SQL);

        // Demo cross-supplier match (FR-6 seed): both fixture hotels live in Moscow.
        $this->addSql(<<<'SQL'
INSERT INTO canonical_hotels (id, name, city, address, normalized_address, latitude, longitude,
                              star_rating, description, check_in_time, check_out_time, photos,
                              primary_supplier_code, updated_at)
VALUES (1, 'Moscow Demo Grand', 'Moscow', 'Demo bridge address', 'demo bridge address',
        '55.7558', '37.6173', 4, NULL, NULL, NULL, '[]'::jsonb, 's1', '2026-01-01T00:00:00+00:00')
SQL);

        $this->addSql(<<<'SQL'
INSERT INTO supplier_hotel_links (supplier_code, supplier_hotel_id, canonical_hotel_id,
                                  match_method, confidence_score, is_locked, raw_payload, linked_at)
VALUES
    ('s1', 'S1-H-000001', 1, 'seed', 1.0, true, '{}'::jsonb, '2026-01-01T00:00:00+00:00'),
    ('s2', 'S2-H-00001', 1, 'seed', 1.0, true, '{}'::jsonb, '2026-01-01T00:00:00+00:00')
SQL);

        $this->addSql("SELECT setval('canonical_room_types_id_seq', (SELECT MAX(id) FROM canonical_room_types))");
        $this->addSql("SELECT setval('canonical_hotels_id_seq', (SELECT MAX(id) FROM canonical_hotels))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM supplier_hotel_links WHERE match_method = 'seed' AND canonical_hotel_id = 1");
        $this->addSql('DELETE FROM canonical_hotels WHERE id = 1');
        $this->addSql('DELETE FROM supplier_room_type_links');
        $this->addSql('DELETE FROM canonical_room_types');
    }
}
