<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cleanup (Variant B): the Doctrine messenger transport is retired — the queue
 * lives on RabbitMQ now. Drop the unused messenger_messages table.
 */
final class Version20261122000006 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the retired Doctrine messenger queue table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS messenger_messages');
    }

    public function down(Schema $schema): void
    {
        // The table was created by Messenger's auto_setup; restoring it is
        // Messenger's job (auto_setup would recreate it), so down() is a no-op.
    }
}
