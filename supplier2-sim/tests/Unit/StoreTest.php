<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier2Sim\State\Store;

final class StoreTest extends TestCase
{
    public function test_reset_clears_counters_and_keeps_admin_config(): void
    {
        $store = new Store();
        $store->mode = 'slow';
        $store->latencyMs = 250;
        $store->errorRate = 0.5;
        $store->cancelReject = true;
        $store->regenerateDump = true;
        $store->webhookDelaySeconds = 30;
        $store->bookingReject = true;
        $store->increment('booking_requests');
        $store->increment('cancel_requests');

        $store->resetRuntime();

        self::assertSame('slow', $store->mode);
        self::assertSame(250, $store->latencyMs);
        self::assertSame(0.5, $store->errorRate);
        self::assertTrue($store->cancelReject);
        self::assertTrue($store->regenerateDump);
        self::assertSame(30, $store->webhookDelaySeconds);
        self::assertTrue($store->bookingReject);
        self::assertSame(0, $store->counters['booking_requests']);
        self::assertSame(0, $store->counters['cancel_requests']);
    }

    public function test_offers_counter_is_present_and_zero(): void
    {
        $store = new Store();

        self::assertArrayHasKey('offers_requests', $store->counters);
        self::assertSame(0, $store->counters['offers_requests']);
    }
}
