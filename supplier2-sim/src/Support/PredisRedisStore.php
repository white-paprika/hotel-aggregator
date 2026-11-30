<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

use Predis\ClientInterface;

final class PredisRedisStore implements RedisStore
{
    public function __construct(private readonly ClientInterface $client)
    {
    }

    public function get(string $key): ?string
    {
        $value = $this->client->get($key);

        return $value === null ? null : (string) $value;
    }

    public function set(string $key, string $value, ?int $ttlSeconds = null): void
    {
        if ($ttlSeconds === null) {
            $this->client->set($key, $value);
        } else {
            $this->client->setex($key, $ttlSeconds, $value);
        }
    }

    public function del(string $key): void
    {
        $this->client->del([$key]);
    }

    public function keys(string $pattern): array
    {
        return $this->client->keys($pattern);
    }
}
