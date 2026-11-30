<?php

declare(strict_types=1);

namespace App\Shared\Domain\Port;

/**
 * Lightweight monotonic counter port for the write path's outcome telemetry
 * (succeeded / duplicate / terminal-by-kind). Decoupled from any concrete
 * backend so unit tests can assert increments and production can scrape a
 * log/cache/statsd backend without touching the handler.
 */
interface CounterInterface
{
    public function increment(string $metric, int $delta = 1): void;
}
