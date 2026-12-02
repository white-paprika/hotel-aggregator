<?php

declare(strict_types=1);

namespace Supplier4Sim\State;

use Supplier4Sim\Support\Clock;
use Supplier4Sim\Support\Json;
use Supplier4Sim\Support\RedisStore;

/**
 * Token bucket keyed by bearer token and endpoint, backed by Redis so buckets
 * are shared and evictable. The clock is whole seconds: each bucket allows its
 * `limit` requests in the same second and refills on the next tick. The
 * injected Clock (not Redis time) drives the math, so tests stay deterministic.
 *
 * S4 exposes only the catalog dump (booking endpoints are a documented
 * follow-up), so `dump` is the only bucket.
 */
final class RateLimiter
{
    public const LIMITS = [
        'dump' => 1,
    ];

    private const PREFIX = 's4:rl:';

    /**
     * @param array<string, int> $limits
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

        $rps = $this->limits[$bucket];
        $now = $this->clock->now();
        $key = self::PREFIX . $token . '|' . $bucket;
        $raw = $this->redis->get($key);
        $state = $raw !== null
            ? Json::decode($raw)
            : ['tokens' => (float) $rps, 'updated_at' => $now];

        $elapsed = $now - (int) $state['updated_at'];
        if ($elapsed > 0) {
            $state['tokens'] = min((float) $rps, (float) $state['tokens'] + ($elapsed * $rps));
            $state['updated_at'] = $now;
        }

        if ((float) $state['tokens'] < 1.0) {
            $this->redis->set($key, Json::encode($state), 3600);
            $missing = 1.0 - (float) $state['tokens'];

            return (int) max(1, (int) ceil($missing / $rps));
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
