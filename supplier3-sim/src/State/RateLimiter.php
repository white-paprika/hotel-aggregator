<?php

declare(strict_types=1);

namespace Supplier3Sim\State;

use Supplier3Sim\Support\Clock;
use Supplier3Sim\Support\Json;
use Supplier3Sim\Support\RedisStore;

/**
 * Token bucket keyed by bearer token and endpoint, backed by Redis. Scroll
 * allows repeated pagination; status polling is the hot path of async bookings.
 */
final class RateLimiter
{
    /** @var array<string, array{rate: float, capacity: float}> */
    public const LIMITS = [
        // 1 page request per minute: the scroll is the slow-cadence pagination
        // seam — the aggregator's per-page cursor persistence is what makes a
        // multi-page catalog converge across scheduled pulls.
        'scroll' => ['rate' => 1 / 60, 'capacity' => 1.0],
        'booking' => ['rate' => 3.0, 'capacity' => 3.0],
        'status' => ['rate' => 20.0, 'capacity' => 20.0],
        'cancel' => ['rate' => 3.0, 'capacity' => 3.0],
    ];

    private const PREFIX = 's3:rl:';

    /**
     * @param array<string, array{rate: float, capacity: float}> $limits
     */
    public function __construct(
        private readonly RedisStore $redis,
        private readonly Clock $clock,
        private readonly array $limits = self::LIMITS,
    ) {
    }

    /**
     * @return int|null Retry-After seconds when the bucket is empty.
     */
    public function consume(string $token, string $bucket): ?int
    {
        if (!isset($this->limits[$bucket])) {
            return null;
        }

        $rate = $this->limits[$bucket]['rate'];
        $capacity = $this->limits[$bucket]['capacity'];
        $now = $this->clock->now();
        $key = self::PREFIX . $token . '|' . $bucket;
        $raw = $this->redis->get($key);
        $state = $raw !== null
            ? Json::decode($raw)
            : ['tokens' => $capacity, 'updated_at' => $now];

        $elapsed = $now - (int) $state['updated_at'];
        if ($elapsed > 0) {
            $state['tokens'] = min($capacity, (float) $state['tokens'] + ($elapsed * $rate));
            $state['updated_at'] = $now;
        }

        if ((float) $state['tokens'] + 1e-9 < 1.0) {
            $this->redis->set($key, Json::encode($state), 3600);
            $missing = 1.0 - (float) $state['tokens'];

            return (int) max(1, (int) ceil($missing / $rate));
        }

        $state['tokens'] = (float) $state['tokens'] - 1.0;
        $this->redis->set($key, Json::encode($state), 3600);

        return null;
    }

    public function reset(): void
    {
        foreach ($this->redis->keys(self::PREFIX . '*') as $key) {
            $this->redis->del($key);
        }
    }
}
