<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'outbox_messages: partial composite index over published rows — the batched keyset purge predicate';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_outbox_published_at ON outbox_messages (published_at, id) WHERE published_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_outbox_published_at');
    }
}
