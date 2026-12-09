<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ingestion_failures: store the failing event updated_at so resolution can compare supplier time to supplier time';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ingestion_failures ADD event_updated_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ingestion_failures DROP COLUMN event_updated_at');
    }
}
