<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

interface RedisStore
{
    public function get(string $key): ?string;

    public function set(string $key, string $value, ?int $ttlSeconds = null): void;

    public function del(string $key): void;

    /**
     * @return list<string>
     */
    public function keys(string $pattern): array;
}
