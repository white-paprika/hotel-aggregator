<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127030001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'outbox relay claim indexes: BitmapOr pair covering the unclaimed and expired-lease branches';
    }

    public function up(Schema $schema): void
    {
        // The claim predicate is an OR of two indexable conditions:
        //   (claimed_at IS NULL)  — never claimed
        //   (claimed_at < expiry) — lease expired (oldest leases first)
        // One partial index per branch lets the planner answer each half in
        // its own order via a BitmapOr, instead of walking the whole
        // published_at IS NULL index and filtering claimed_at row by row —
        // which degrades to O(leased backlog) per claim once a crash or
        // broker outage leases a large front of the outbox.
        $this->addSql(<<<'SQL'
CREATE INDEX idx_outbox_claimable_unclaimed
    ON outbox_messages (created_at)
    WHERE published_at IS NULL AND claimed_at IS NULL
SQL);
        $this->addSql(<<<'SQL'
CREATE INDEX idx_outbox_claimable_expired
    ON outbox_messages (claimed_at)
    WHERE published_at IS NULL AND claimed_at IS NOT NULL
SQL);

        // superseded by the pair above (its only consumer was the claim query)
        $this->addSql('DROP INDEX idx_outbox_pending');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_outbox_pending ON outbox_messages (created_at) WHERE published_at IS NULL');
        $this->addSql('DROP INDEX idx_outbox_claimable_expired');
        $this->addSql('DROP INDEX idx_outbox_claimable_unclaimed');
    }
}
