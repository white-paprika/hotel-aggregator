<?php

declare(strict_types=1);

namespace Supplier2Sim\State;

use Supplier2Sim\Support\Clock;
use Supplier2Sim\Support\Json;
use Supplier2Sim\Support\RedisStore;

final class IdempotencyStore
{
    public const TTL_SECONDS = 86400;

    private const PREFIX = 's2:idem:';

    public function __construct(
        private readonly RedisStore $redis,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Replay returns the stored status, except an original 201/202 is replayed as 200.
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    public function get(string $key): ?array
    {
        $raw = $this->redis->get(self::PREFIX . $key);
        if ($raw === null) {
            return null;
        }

        $entry = Json::decode($raw);
        if ($this->clock->now() >= (int) $entry['created_at'] + self::TTL_SECONDS) {
            $this->redis->del(self::PREFIX . $key);

            return null;
        }

        return [
            'status' => in_array((int) $entry['status'], [201, 202], true) ? 200 : (int) $entry['status'],
            'body' => $entry['response'],
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    public function put(string $key, int $status, array $response): void
    {
        $this->redis->set(
            self::PREFIX . $key,
            Json::encode([
                'response' => $response,
                'status' => $status,
                'created_at' => $this->clock->now(),
            ]),
            self::TTL_SECONDS + 3600,
        );
    }

    public function activeCount(): int
    {
        $now = $this->clock->now();
        $count = 0;
        foreach ($this->redis->keys(self::PREFIX . '*') as $key) {
            $raw = $this->redis->get($key);
            if ($raw === null) {
                continue;
            }
            $entry = Json::decode($raw);
            if ($now < (int) $entry['created_at'] + self::TTL_SECONDS) {
                $count++;
            }
        }

        return $count;
    }

    public function clear(): void
    {
        foreach ($this->redis->keys(self::PREFIX . '*') as $key) {
            $this->redis->del($key);
        }
    }
}
