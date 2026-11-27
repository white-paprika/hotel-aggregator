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

    private int $messagesSinceRenewal = 0;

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
     * One id is about to be attempted — it leaves the "not yet attempted" set,
     * which is exactly the set a renewal must re-lease.
     */
    public function advance(): void
    {
        array_shift($this->pending);
    }

    /**
     * Records a successful send; returns true when the lease should be renewed
     * now (message threshold reached or interval elapsed) and resets the cadence.
     */
    public function recordSuccessfulSend(): bool
    {
        if (++$this->messagesSinceRenewal < $this->renewEveryMessages && microtime(true) < $this->renewAt) {
            return false;
        }

        $this->messagesSinceRenewal = 0;
        $this->renewAt = microtime(true) + $this->renewIntervalSeconds;

        return true;
    }

    /**
     * @return list<string>
     */
    public function pendingIds(): array
    {
        return $this->pending;
    }
}
