<?php

declare(strict_types=1);

namespace Supplier1Sim\Support;

/**
 * In-memory RedisStore for unit tests. TTL is ignored for reads — the
 * repositories compute expiry from the injected Clock, not from Redis TTL.
 */
final class ArrayRedisStore implements RedisStore
{
    /** @var array<string, string> */
    private array $data = [];

    public function get(string $key): ?string
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, string $value, ?int $ttlSeconds = null): void
    {
        $this->data[$key] = $value;
    }

    public function del(string $key): void
    {
        unset($this->data[$key]);
    }

    public function keys(string $pattern): array
    {
        $regex = '#^' . str_replace('\\*', '.*', preg_quote($pattern, '#')) . '$#';
        $out = [];
        foreach (array_keys($this->data) as $key) {
            if (preg_match($regex, $key) === 1) {
                $out[] = $key;
            }
        }

        return $out;
    }
}
