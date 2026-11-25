<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125040001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ingestion_failures: machine-readable failure_kind + failure lifecycle (resolved_at)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE ingestion_failures
    ADD COLUMN failure_kind VARCHAR(32) NOT NULL DEFAULT 'invalid_data',
    ADD COLUMN resolved_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL
SQL);
        $this->addSql(<<<'SQL'
CREATE INDEX idx_ingestion_failures_unresolved
    ON ingestion_failures (supplier_code, supplier_hotel_id)
    WHERE resolved_at IS NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_ingestion_failures_unresolved');
        $this->addSql('ALTER TABLE ingestion_failures DROP COLUMN failure_kind, DROP COLUMN resolved_at');
    }
}
