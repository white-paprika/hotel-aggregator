<?php

declare(strict_types=1);

namespace Supplier1Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier1Sim\State\Store;

final class StoreTest extends TestCase
{
    public function test_reset_clears_counters_and_keeps_admin_config(): void
    {
        $store = new Store();
        $store->mode = 'slow';
        $store->latencyMs = 250;
        $store->errorRate = 0.5;
        $store->cancelReject = true;
        $store->mutateDump = true;
        $store->increment('offers_requests');
        $store->increment('dump_requests');

        $store->resetRuntime();

        self::assertSame('slow', $store->mode);
        self::assertSame(250, $store->latencyMs);
        self::assertSame(0.5, $store->errorRate);
        self::assertTrue($store->cancelReject);
        self::assertTrue($store->mutateDump);
        self::assertSame(0, $store->counters['offers_requests']);
        self::assertSame(0, $store->counters['dump_requests']);
    }
}
