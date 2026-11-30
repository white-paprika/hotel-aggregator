<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier3Sim\State\IdempotencyStore;
use Supplier3Sim\Support\ArrayRedisStore;
use Supplier3Sim\Support\FrozenClock;

final class IdempotencyStoreTest extends TestCase
{
    public function test_replay_of_202_is_200_with_the_same_body(): void
    {
        $clock = new FrozenClock(1_000);
        $store = new IdempotencyStore(new ArrayRedisStore(), $clock);
        $body = ['booking_ref' => 'S3-BK-abc', 'status' => 'pending'];

        $store->put('booking:key', 202, $body);
        $hit = $store->get('booking:key');

        self::assertNotNull($hit);
        self::assertSame(200, $hit['status']);
        self::assertSame($body, $hit['body']);
    }

    public function test_entry_expires_at_24h(): void
    {
        $clock = new FrozenClock(5_000);
        $store = new IdempotencyStore(new ArrayRedisStore(), $clock);
        $store->put('booking:key', 202, ['booking_ref' => 'S3-BK-abc']);

        $clock->set(5_000 + IdempotencyStore::TTL_SECONDS - 1);
        self::assertNotNull($store->get('booking:key'));

        $clock->set(5_000 + IdempotencyStore::TTL_SECONDS);
        self::assertNull($store->get('booking:key'));
        self::assertSame(0, $store->activeCount());
    }
}
