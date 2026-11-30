<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier3Sim\State\Store;

final class StoreTest extends TestCase
{
    public function test_reset_clears_counters_and_keeps_admin_config(): void
    {
        $store = new Store();
        $store->mode = 'slow';
        $store->latencyMs = 250;
        $store->errorRate = 0.5;
        $store->cancelReject = true;
        $store->bookingReject = true;
        $store->confirmAfterSeconds = 30;
        $store->increment('booking_requests');
        $store->increment('scroll_requests');

        $store->resetRuntime();

        self::assertSame('slow', $store->mode);
        self::assertSame(250, $store->latencyMs);
        self::assertSame(0.5, $store->errorRate);
        self::assertTrue($store->cancelReject);
        self::assertTrue($store->bookingReject);
        self::assertSame(30, $store->confirmAfterSeconds);
        self::assertSame(0, $store->counters['booking_requests']);
        self::assertSame(0, $store->counters['scroll_requests']);
    }

    public function test_offers_counter_is_present_and_zero(): void
    {
        $store = new Store();

        self::assertArrayHasKey('offers_requests', $store->counters);
        self::assertSame(0, $store->counters['offers_requests']);
    }
}
