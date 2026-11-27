<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

/**
 * Lease cadence for one relay batch: tracks the ids not yet attempted and the
 * renewal clock, so the relay loop stays free of bookkeeping state. A renewal
 * is due every N seconds since the last one — in healthy operation a batch
 * finishes far below that and this never fires. Time-only on purpose: the
 * wall-clock tick is the only trigger that tightens the lease-aging bound,
 * and message-count triggers only added needless multi-row UPDATEs in fast
 * batches.
 */
final class BatchLease
{
    /** @var list<string> */
    private array $pending;

    private float $renewAt;

    /**
     * @param list<string> $ids
     */
    public function __construct(
        array $ids,
        private readonly float $renewIntervalSeconds,
    ) {
        $this->pending = $ids;
        $this->renewAt = microtime(true) + $renewIntervalSeconds;
    }

    /**
     * The id was attempted — remove exactly this id from the not-yet-attempted
     * set (the set a renewal re-leases). Id-based, so the lease can never
     * drift from the loop's iteration order.
     */
    public function removePending(string $id): void
    {
        $this->pending = array_values(array_filter(
            $this->pending,
            static fn (string $pendingId): bool => $pendingId !== $id,
        ));
    }

    /**
     * Has the interval elapsed since the last renewal? Pure check — does not
     * change state.
     */
    public function isRenewalDue(): bool
    {
        return microtime(true) >= $this->renewAt;
    }

    /**
     * The caller renewed the lease — restart the clock.
     */
    public function markRenewed(): void
    {
        $this->renewAt = microtime(true) + $this->renewIntervalSeconds;
    }

    /**
     * @return list<string>
     */
    public function pendingIds(): array
    {
        return $this->pending;
    }
}
