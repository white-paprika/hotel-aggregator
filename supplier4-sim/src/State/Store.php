<?php

declare(strict_types=1);

namespace Supplier4Sim\State;

/**
 * Only the admin control flags and request counters live in-process. All other
 * runtime state (rate limits) is external (Redis). These flags are small,
 * fixed, and process-local test controls.
 */
final class Store
{
    public string $mode = 'up';

    public int $latencyMs = 0;

    public float $errorRate = 0.0;

    /**
     * When > 0, the dump stream is cut off mid-record after this many lines —
     * a genuine truncated chunked response for the aggregator's loud-failure
     * path. 0 = off.
     */
    public int $truncateDumpAfterLines = 0;

    public bool $mutateDump = false;

    /** @var array{dump_requests: int, truncated_dumps: int} */
    public array $counters = [
        'dump_requests' => 0,
        'truncated_dumps' => 0,
    ];

    public function increment(string $counter): void
    {
        $this->counters[$counter]++;
    }

    public function resetRuntime(): void
    {
        foreach ($this->counters as $name => $_) {
            $this->counters[$name] = 0;
        }
    }
}
