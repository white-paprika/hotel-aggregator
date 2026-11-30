<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Appends undecodable bodies to the durable `poisoned_messages` dead-letter
 * table. The messenger row is acked/deleted; this is the only durable trace of
 * a poisoned body (raw body + headers + reason).
 */
final class PoisonedMessageQuarantine implements PoisonedMessageQuarantineInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function record(string $body, string $headers, string $reason, string $bodyHash): string
    {
        $id = (string) Uuid::v7();

        $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO poisoned_messages (id, body_hash, body, headers, failure_reason, occurred_at)
VALUES (:id, :body_hash, :body, :headers, :failure_reason, :occurred_at)
SQL,
            [
                'id' => $id,
                'body_hash' => $bodyHash,
                'body' => $body,
                'headers' => $headers,
                'failure_reason' => $reason,
                'occurred_at' => $this->clock->now(),
            ],
            [
                'id' => Types::GUID,
                'body_hash' => Types::STRING,
                'body' => Types::STRING,
                'headers' => Types::STRING,
                'failure_reason' => Types::STRING,
                'occurred_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $id;
    }
}
