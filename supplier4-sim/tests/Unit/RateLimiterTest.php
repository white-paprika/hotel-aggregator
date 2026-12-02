<?php

declare(strict_types=1);

namespace Supplier4Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier4Sim\State\RateLimiter;
use Supplier4Sim\Support\ArrayRedisStore;
use Supplier4Sim\Support\FrozenClock;

final class RateLimiterTest extends TestCase
{
    public function test_dump_bucket_rejects_the_second_call_and_refills_next_second(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'dump'));
        self::assertSame(1, $limiter->consume('token-a', 'dump'));

        $clock->advance(1);

        self::assertNull($limiter->consume('token-a', 'dump'));
    }

    public function test_buckets_are_per_token(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'dump'));
        self::assertSame(1, $limiter->consume('token-a', 'dump'));
        self::assertNull($limiter->consume('token-b', 'dump'));
    }

    public function test_unknown_buckets_are_not_limited(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'bookings'));
        self::assertNull($limiter->consume('token-a', 'bookings'));
    }

    public function test_reset_clears_buckets(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);
        $limiter->consume('token-a', 'dump');
        $limiter->reset();

        self::assertNull($limiter->consume('token-a', 'dump'));
    }
}
