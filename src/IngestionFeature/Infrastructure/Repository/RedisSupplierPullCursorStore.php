<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Repository;

use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Redis-backed pull frontier: keys `pull_cursor:<supplier>` (small strings,
 * no TTL — the frontier must survive between scheduled runs).
 */
final class RedisSupplierPullCursorStore implements SupplierPullCursorStoreInterface
{
    private const KEY_PREFIX = 'pull_cursor:';

    public function __construct(private readonly RedisAdapter $cache)
    {
    }

    public function get(string $supplierCode): ?string
    {
        $value = $this->cache->getItem(self::KEY_PREFIX . $supplierCode)->get();

        return is_string($value) ? $value : null;
    }

    public function set(string $supplierCode, string $cursor): void
    {
        $item = $this->cache->getItem(self::KEY_PREFIX . $supplierCode);
        $item->set($cursor);
        $this->cache->save($item);
    }
}
