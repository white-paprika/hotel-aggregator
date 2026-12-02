<?php

declare(strict_types=1);

namespace Supplier4Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier4Sim\State\Store;

final class StoreTest extends TestCase
{
    public function test_reset_clears_counters_and_keeps_admin_config(): void
    {
        $store = new Store();
        $store->mode = 'slow';
        $store->latencyMs = 250;
        $store->errorRate = 0.5;
        $store->truncateDumpAfterLines = 3;
        $store->mutateDump = true;
        $store->increment('truncated_dumps');
        $store->increment('dump_requests');

        $store->resetRuntime();

        self::assertSame('slow', $store->mode);
        self::assertSame(250, $store->latencyMs);
        self::assertSame(0.5, $store->errorRate);
        self::assertSame(3, $store->truncateDumpAfterLines);
        self::assertTrue($store->mutateDump);
        self::assertSame(0, $store->counters['truncated_dumps']);
        self::assertSame(0, $store->counters['dump_requests']);
    }
}
