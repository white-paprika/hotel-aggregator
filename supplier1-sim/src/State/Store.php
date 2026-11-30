<?php

declare(strict_types=1);

namespace Supplier1Sim\State;

/**
 * Only the admin control flags and request counters live in-process. All other
 * runtime state (bookings, reservations, offers, idempotency, rate limits) is
 * external: Postgres or Redis. These flags are small, fixed, and process-local
 * test controls.
 */
final class Store
{
    public string $mode = 'up';

    public int $latencyMs = 0;

    public float $errorRate = 0.0;

    public bool $cancelReject = false;

    public bool $mutateDump = false;

    /** @var array{dump_requests: int, offers_requests: int, booking_requests: int, cancel_requests: int} */
    public array $counters = [
        'dump_requests' => 0,
        'offers_requests' => 0,
        'booking_requests' => 0,
        'cancel_requests' => 0,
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
