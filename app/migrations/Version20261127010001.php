<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127010001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'outbox_messages: claimed_at lease column for the publish-outside-transaction relay';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE outbox_messages
    ADD COLUMN claimed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN claimed_at');
    }
}
