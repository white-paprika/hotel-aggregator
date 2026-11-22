<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * Domain port for the transactional outbox. Written by the pull (same
 * transaction as the raw snapshot), read by the relay, which marks rows
 * published after the broker confirms.
 */
interface OutboxRepositoryInterface
{
    public function append(string $messageType, string $payload): string;

    /**
     * Claims pending rows for publishing. Must be called inside a transaction:
     * SELECT … FOR UPDATE SKIP LOCKED — several relays never take the same rows.
     *
     * @return list<OutboxItem>
     */
    public function claimLocked(int $limit): array;

    public function markPublished(string $id): void;
}
