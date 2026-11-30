<?php

declare(strict_types=1);

namespace Supplier1Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\Support\ArrayRedisStore;
use Supplier1Sim\Support\FrozenClock;

final class IdempotencyStoreTest extends TestCase
{
    public function test_replay_of_201_is_200_with_the_same_body(): void
    {
        $clock = new FrozenClock(1_000);
        $store = new IdempotencyStore(new ArrayRedisStore(), $clock);
        $body = ['booking_ref' => 'S1-BK-abc', 'status' => 'confirmed'];

        $store->put('booking:key', 201, $body);

        $first = $store->get('booking:key');
        $second = $store->get('booking:key');

        self::assertNotNull($first);
        self::assertSame(200, $first['status']);
        self::assertSame($body, $first['body']);
        self::assertSame($first, $second);
    }

    public function test_replay_keeps_non_201_status(): void
    {
        $clock = new FrozenClock(1_000);
        $store = new IdempotencyStore(new ArrayRedisStore(), $clock);
        $body = ['booking_ref' => 'S1-BK-abc', 'status' => 'cancelled'];

        $store->put('cancel:key', 200, $body);
        $hit = $store->get('cancel:key');

        self::assertNotNull($hit);
        self::assertSame(200, $hit['status']);
        self::assertSame($body, $hit['body']);
    }

    public function test_entry_expires_at_24h(): void
    {
        $clock = new FrozenClock(5_000);
        $store = new IdempotencyStore(new ArrayRedisStore(), $clock);
        $store->put('booking:key', 201, ['booking_ref' => 'S1-BK-abc']);

        $clock->set(5_000 + IdempotencyStore::TTL_SECONDS - 1);
        self::assertNotNull($store->get('booking:key'));

        $clock->set(5_000 + IdempotencyStore::TTL_SECONDS);
        self::assertNull($store->get('booking:key'));
        self::assertSame(0, $store->activeCount());
    }
}
