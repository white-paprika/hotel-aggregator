<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tiered raw snapshots: raw_payload becomes nullable, raw_payload_ref points at the blob';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE supplier_hotel_links ALTER COLUMN raw_payload DROP NOT NULL');
        $this->addSql('ALTER TABLE supplier_hotel_links ADD raw_payload_ref JSONB DEFAULT NULL');
        $this->addSql(<<<'SQL'
ALTER TABLE supplier_hotel_links
    ADD CONSTRAINT chk_supplier_hotel_links_raw_tier
    CHECK ((raw_payload IS NULL) <> (raw_payload_ref IS NULL))
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE supplier_hotel_links DROP CONSTRAINT chk_supplier_hotel_links_raw_tier');
        $this->addSql('ALTER TABLE supplier_hotel_links DROP COLUMN raw_payload_ref');
        $this->addSql('ALTER TABLE supplier_hotel_links ALTER COLUMN raw_payload SET NOT NULL');
    }
}
