<?php

declare(strict_types=1);

namespace Supplier1Sim\State;

use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Json;
use Supplier1Sim\Support\RedisStore;

final class OfferStore
{
    public const TTL_SECONDS = 1800;

    private const RETAIN_AFTER_EXPIRY = 86400;

    private const PREFIX = 's1:offer:';

    public function __construct(
        private readonly RedisStore $redis,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $offer
     */
    public function put(array $offer): void
    {
        $this->purge();
        $this->redis->set(
            self::PREFIX . $offer['offer_id'],
            Json::encode($offer),
            self::TTL_SECONDS + self::RETAIN_AFTER_EXPIRY,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $raw = $this->redis->get(self::PREFIX . $id);

        return $raw === null ? null : Json::decode($raw);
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
            $offer = Json::decode($raw);
            if ((int) $offer['expires_at'] >= $now) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Drop offers that expired more than a day ago. Recently expired offers stay
     * so a late book still returns 410 OFFER_EXPIRED instead of 404.
     */
    public function purge(): void
    {
        $cutoff = $this->clock->now() - self::RETAIN_AFTER_EXPIRY;
        foreach ($this->redis->keys(self::PREFIX . '*') as $key) {
            $raw = $this->redis->get($key);
            if ($raw === null) {
                continue;
            }
            $offer = Json::decode($raw);
            if ((int) $offer['expires_at'] < $cutoff) {
                $this->redis->del($key);
            }
        }
    }

    public function clear(): void
    {
        foreach ($this->redis->keys(self::PREFIX . '*') as $key) {
            $this->redis->del($key);
        }
    }
}
