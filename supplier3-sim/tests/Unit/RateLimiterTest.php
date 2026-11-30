<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier3Sim\State\RateLimiter;
use Supplier3Sim\Support\ArrayRedisStore;
use Supplier3Sim\Support\FrozenClock;

final class RateLimiterTest extends TestCase
{
    public function test_scroll_bucket_one_per_minute(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        self::assertNull($limiter->consume('token-a', 'scroll'));
        self::assertSame(60, $limiter->consume('token-a', 'scroll'));

        $clock->advance(60);
        self::assertNull($limiter->consume('token-a', 'scroll'));
    }

    public function test_booking_bucket_three_rps(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        for ($i = 0; $i < 3; $i++) {
            self::assertNull($limiter->consume('token-a', 'booking'));
        }
        self::assertSame(1, $limiter->consume('token-a', 'booking'));
    }

    public function test_status_bucket_twenty_rps(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);

        for ($i = 0; $i < 20; $i++) {
            self::assertNull($limiter->consume('token-a', 'status'));
        }
        self::assertSame(1, $limiter->consume('token-a', 'status'));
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

    public function test_reset_clears_buckets(): void
    {
        $clock = new FrozenClock(1_000);
        $limiter = new RateLimiter(new ArrayRedisStore(), $clock);
        $limiter->consume('token-a', 'scroll');
        $limiter->reset();

        self::assertNull($limiter->consume('token-a', 'scroll'));
    }
}
