<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Transactional outbox: the pull's raw snapshot + this row commit in one
 * transaction; the relay publishes to RabbitMQ (at-least-once) and marks
 * published_at. Duplicate publishes are absorbed by the consumer's inbox.
 */
final class Version20261122000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Outbox table for the RabbitMQ relay (Variant B: broker swap, shared DB)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE outbox_messages (
    id UUID NOT NULL,
    message_type VARCHAR(255) NOT NULL,
    payload TEXT NOT NULL,
    created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    published_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
    PRIMARY KEY (id)
)
SQL);
        $this->addSql('CREATE INDEX idx_outbox_pending ON outbox_messages (created_at) WHERE published_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outbox_messages');
    }
}
