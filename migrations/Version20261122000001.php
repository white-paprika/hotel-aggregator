<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 2 schema: canonical model (golden record + provenance bridge),
 * declared room-type vocabulary, and the ingestion dedupe inbox.
 */
final class Version20261122000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 2 canonical schema: hotels, links, room types, inbox';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE canonical_hotels (
    id BIGSERIAL NOT NULL,
    name VARCHAR(255) NOT NULL,
    city VARCHAR(255) NOT NULL,
    address VARCHAR(255) DEFAULT NULL,
    normalized_address VARCHAR(255) DEFAULT NULL,
    latitude VARCHAR(20) NOT NULL,
    longitude VARCHAR(20) NOT NULL,
    star_rating SMALLINT NOT NULL,
    description TEXT DEFAULT NULL,
    check_in_time VARCHAR(5) DEFAULT NULL,
    check_out_time VARCHAR(5) DEFAULT NULL,
    photos JSONB NOT NULL,
    primary_supplier_code VARCHAR(8) NOT NULL,
    updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    PRIMARY KEY (id)
)
SQL);

        $this->addSql('CREATE INDEX idx_canonical_hotels_city ON canonical_hotels (city)');

        $this->addSql(<<<'SQL'
CREATE TABLE supplier_hotel_links (
    supplier_code VARCHAR(8) NOT NULL,
    supplier_hotel_id VARCHAR(64) NOT NULL,
    canonical_hotel_id BIGINT DEFAULT NULL,
    match_method VARCHAR(16) NOT NULL,
    confidence_score NUMERIC(3, 2) NOT NULL DEFAULT 1.0,
    is_locked BOOLEAN NOT NULL DEFAULT false,
    raw_payload JSONB NOT NULL,
    linked_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
    PRIMARY KEY (supplier_code, supplier_hotel_id)
)
SQL);

        $this->addSql('CREATE INDEX idx_supplier_hotel_links_canonical ON supplier_hotel_links (canonical_hotel_id)');
        $this->addSql('ALTER TABLE supplier_hotel_links ADD CONSTRAINT fk_shl_canonical FOREIGN KEY (canonical_hotel_id) REFERENCES canonical_hotels (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql(<<<'SQL'
CREATE TABLE canonical_room_types (
    id BIGSERIAL NOT NULL,
    name VARCHAR(64) NOT NULL,
    PRIMARY KEY (id)
)
SQL);

        $this->addSql('CREATE UNIQUE INDEX uniq_canonical_room_types_name ON canonical_room_types (name)');

        $this->addSql(<<<'SQL'
CREATE TABLE supplier_room_type_links (
    supplier_code VARCHAR(8) NOT NULL,
    supplier_room_type_name VARCHAR(64) NOT NULL,
    canonical_room_type_id BIGINT NOT NULL,
    PRIMARY KEY (supplier_code, supplier_room_type_name)
)
SQL);

        $this->addSql('ALTER TABLE supplier_room_type_links ADD CONSTRAINT fk_srtl_canonical FOREIGN KEY (canonical_room_type_id) REFERENCES canonical_room_types (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql(<<<'SQL'
CREATE TABLE ingestion_inbox (
    message_id UUID NOT NULL,
    consumed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    PRIMARY KEY (message_id)
)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ingestion_inbox');
        $this->addSql('DROP TABLE supplier_room_type_links');
        $this->addSql('DROP TABLE canonical_room_types');
        $this->addSql('DROP TABLE supplier_hotel_links');
        $this->addSql('DROP TABLE canonical_hotels');
    }
}
