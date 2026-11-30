<?php

declare(strict_types=1);

namespace Supplier2Sim\State;

/**
 * Only admin control flags and request counters live in-process. Bookings,
 * reservations, webhooks, idempotency and rate limits are external (Postgres /
 * Redis). Flags are small, fixed, process-local test controls.
 */
final class Store
{
    public string $mode = 'up';

    public int $latencyMs = 0;

    public float $errorRate = 0.0;

    public bool $cancelReject = false;

    public bool $regenerateDump = false;

    public int $webhookDelaySeconds = 0;

    public bool $bookingReject = false;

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
