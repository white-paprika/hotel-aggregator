<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130120001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'raw_quarantine: slim index over rejected supplier records (bodies live in minio)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE raw_quarantine (
    id UUID NOT NULL,
    supplier_code VARCHAR(8) NOT NULL,
    supplier_hotel_id VARCHAR(64) NOT NULL,
    reason_code VARCHAR(32) NOT NULL,
    object_key VARCHAR(255) NOT NULL,
    size_bytes BIGINT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    resolved_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
    PRIMARY KEY (id)
)
SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_raw_quarantine_sha256 ON raw_quarantine (sha256)');
        $this->addSql('CREATE INDEX idx_raw_quarantine_supplier ON raw_quarantine (supplier_code, supplier_hotel_id)');
        $this->addSql('CREATE INDEX idx_raw_quarantine_unresolved ON raw_quarantine (supplier_code, supplier_hotel_id) WHERE resolved_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE raw_quarantine');
    }
}
