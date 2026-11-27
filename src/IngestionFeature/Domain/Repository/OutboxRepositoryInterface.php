<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * Domain port for the transactional outbox. Written by the pull (same
 * transaction as the raw snapshot), read by the relay, which claims rows
 * under a lease, publishes them, and marks them published.
 */
interface OutboxRepositoryInterface
{
    public function append(string $messageType, string $payload): string;

    /**
     * Claims claimable rows — pending AND unclaimed, or whose lease expired —
     * and stamps their claimed_at lease. Must run in a short transaction:
     * FOR UPDATE SKIP LOCKED, so several relays never take the same rows.
     * Expiry is computed with the DATABASE clock (SQL-side now()) to avoid
     * app/DB clock skew.
     *
     * @return list<OutboxItem>
     */
    public function claimLocked(int $limit, int $claimExpirySeconds): array;

    /**
     * Marks the given ids as published (one batch statement).
     *
     * @param list<string> $ids
     */
    public function markPublished(array $ids): int;

    /**
     * Lease renewal: re-stamps claimed_at for the ids still being published,
     * so a slow-but-healthy batch cannot outlive its own lease. Idempotent
     * single statement; if it fails, the lease simply expires — the reclaim
     * may overlap and re-publish (duplicates absorbed by the consumer inbox).
     *
     * @param list<string> $ids
     */
    public function renewClaim(array $ids): void;
}
