<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier2Sim\State\RateLimiter;
use Supplier2Sim\Support\ArrayRedisStore;
use Supplier2Sim\Support\FrozenClock;

final class RateLimiterTest extends TestCase
{
    public function test_dump_bucket_rejects_second_call_with_retry_after_600(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'dump'));
        self::assertSame(600, $limiter->consume('token-a', 'dump'));

        $clock->advance(600);
        self::assertNull($limiter->consume('token-a', 'dump'));
    }

    public function test_dump_bucket_refills_partway(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);
        $limiter->consume('token-a', 'dump');

        $clock->advance(300);
        self::assertSame(300, $limiter->consume('token-a', 'dump'));

        $clock->advance(300);
        self::assertNull($limiter->consume('token-a', 'dump'));
    }

    public function test_booking_bucket_three_rps(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        for ($i = 0; $i < 3; $i++) {
            self::assertNull($limiter->consume('token-a', 'booking'));
        }
        self::assertSame(1, $limiter->consume('token-a', 'booking'));

        $clock->advance(1);
        self::assertNull($limiter->consume('token-a', 'booking'));
    }

    public function test_cancel_bucket_three_rps(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        for ($i = 0; $i < 3; $i++) {
            self::assertNull($limiter->consume('token-a', 'cancel'));
        }
        self::assertSame(1, $limiter->consume('token-a', 'cancel'));
    }

    public function test_buckets_are_per_token(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'dump'));
        self::assertSame(600, $limiter->consume('token-a', 'dump'));
        self::assertNull($limiter->consume('token-b', 'dump'));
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
