<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

/**
 * Lease cadence for one relay batch: tracks the ids not yet attempted and the
 * renewal clock, so the relay loop stays free of bookkeeping state. A renewal
 * is due after N successful sends or T seconds since the last one — in healthy
 * operation a batch finishes below both thresholds and this never fires.
 */
final class BatchLease
{
    /** @var list<string> */
    private array $pending;

    private int $sendsSinceRenewal = 0;

    private float $renewAt;

    /**
     * @param list<string> $ids
     */
    public function __construct(
        array $ids,
        private readonly int $renewEveryMessages,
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
     * A send succeeded — feed the renewal cadence.
     */
    public function recordSuccessfulSend(): void
    {
        ++$this->sendsSinceRenewal;
    }

    /**
     * Has the message threshold or the interval been reached since the last
     * renewal? Pure check — does not change state.
     */
    public function isRenewalDue(): bool
    {
        return $this->sendsSinceRenewal >= $this->renewEveryMessages || microtime(true) >= $this->renewAt;
    }

    /**
     * The caller renewed the lease — restart the cadence.
     */
    public function markRenewed(): void
    {
        $this->sendsSinceRenewal = 0;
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
