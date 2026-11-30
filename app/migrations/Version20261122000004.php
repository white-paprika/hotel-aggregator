<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Durable record of events that violated a canonical invariant (domain/data
 * failures). Terminal by design: never retried, never in the Messenger failed
 * queue.
 */
final class Version20261122000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ingestion domain/data-failure record table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE ingestion_failures (
    id UUID NOT NULL,
    message_id UUID NOT NULL,
    supplier_code VARCHAR(8) NOT NULL,
    supplier_hotel_id VARCHAR(64) NOT NULL,
    failure_reason TEXT NOT NULL,
    occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        $this->addSql('CREATE INDEX idx_ingestion_failures_supplier ON ingestion_failures (supplier_code, supplier_hotel_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ingestion_failures');
    }
}
