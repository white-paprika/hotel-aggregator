<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Durable dead-letter quarantine for undecodable (poisoned) message bodies.
 */
final class Version20261122000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Poisoned-message dead-letter quarantine table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE poisoned_messages (
    id UUID NOT NULL,
    body_hash VARCHAR(32) NOT NULL,
    body TEXT NOT NULL,
    headers TEXT NOT NULL,
    failure_reason TEXT NOT NULL,
    occurred_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    PRIMARY KEY (id)
)
SQL);
        $this->addSql('CREATE INDEX idx_poisoned_messages_body_hash ON poisoned_messages (body_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE poisoned_messages');
    }
}
