<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger;

use App\IngestionFeature\Infrastructure\Messenger\BatchLease;
use PHPUnit\Framework\TestCase;

final class BatchLeaseTest extends TestCase
{
    public function testRenewalFiresAtTheMessageThresholdAndResetsOnMarkRenewed(): void
    {
        $lease = new BatchLease(['a', 'b', 'c', 'd'], renewEveryMessages: 3, renewIntervalSeconds: 3600.0);

        $lease->recordSuccessfulSend();
        self::assertFalse($lease->isRenewalDue());
        $lease->recordSuccessfulSend();
        self::assertFalse($lease->isRenewalDue());

        $lease->recordSuccessfulSend();
        self::assertTrue($lease->isRenewalDue());

        $lease->markRenewed();
        self::assertFalse($lease->isRenewalDue()); // counter reset

        $lease->recordSuccessfulSend();
        $lease->recordSuccessfulSend();
        self::assertFalse($lease->isRenewalDue());
        $lease->recordSuccessfulSend();
        self::assertTrue($lease->isRenewalDue());
    }

    public function testRemovePendingDropsExactlyTheGivenId(): void
    {
        $lease = new BatchLease(['a', 'b', 'c'], 50, 3600.0);

        $lease->removePending('b');

        self::assertSame(['a', 'c'], $lease->pendingIds());

        $lease->removePending('a');
        $lease->removePending('c');

        self::assertSame([], $lease->pendingIds());
    }

    public function testRenewalFiresAtTheTimeThreshold(): void
    {
        $lease = new BatchLease(['a'], renewEveryMessages: 1000, renewIntervalSeconds: 0.1);

        $lease->recordSuccessfulSend();
        self::assertFalse($lease->isRenewalDue());

        usleep(120_000); // past the 0.1s interval

        self::assertTrue($lease->isRenewalDue());

        $lease->markRenewed();
        self::assertFalse($lease->isRenewalDue()); // clock reset
    }
}
