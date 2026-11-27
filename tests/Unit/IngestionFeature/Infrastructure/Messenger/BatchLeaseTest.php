<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger;

use App\IngestionFeature\Infrastructure\Messenger\BatchLease;
use PHPUnit\Framework\TestCase;

final class BatchLeaseTest extends TestCase
{
    public function testRenewalFiresAtTheTimeThresholdAndResetsOnMarkRenewed(): void
    {
        $lease = new BatchLease(['a', 'b', 'c'], renewIntervalSeconds: 0.1);

        self::assertFalse($lease->isRenewalDue());

        usleep(120_000); // past the 0.1s interval

        self::assertTrue($lease->isRenewalDue());

        $lease->markRenewed();
        self::assertFalse($lease->isRenewalDue()); // clock reset
    }

    public function testRemovePendingDropsExactlyTheGivenId(): void
    {
        $lease = new BatchLease(['a', 'b', 'c'], 3600.0);

        $lease->removePending('b');

        self::assertSame(['a', 'c'], $lease->pendingIds());

        $lease->removePending('a');
        $lease->removePending('c');

        self::assertSame([], $lease->pendingIds());
    }
}
