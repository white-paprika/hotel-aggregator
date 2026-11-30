<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

use Predis\Client;

final class RedisFactory
{
    public static function fromUrl(string $url): RedisStore
    {
        return new PredisRedisStore(new Client($url));
    }
}
