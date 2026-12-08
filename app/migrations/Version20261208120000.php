<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'raw_quarantine: unique key widened to (supplier_code, supplier_hotel_id, sha256) — re-quarantine is idempotent per supplier record';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_raw_quarantine_sha256');
        $this->addSql('CREATE UNIQUE INDEX uniq_raw_quarantine_record ON raw_quarantine (supplier_code, supplier_hotel_id, sha256)');
        $this->addSql('DROP INDEX idx_raw_quarantine_supplier');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_raw_quarantine_supplier ON raw_quarantine (supplier_code, supplier_hotel_id)');
        $this->addSql('DROP INDEX uniq_raw_quarantine_record');
        $this->addSql('CREATE UNIQUE INDEX uniq_raw_quarantine_sha256 ON raw_quarantine (sha256)');
    }
}
