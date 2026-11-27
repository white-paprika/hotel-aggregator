<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger;

use App\IngestionFeature\Infrastructure\Messenger\BatchLease;
use PHPUnit\Framework\TestCase;

final class BatchLeaseTest extends TestCase
{
    public function testRenewalFiresAtTheMessageThresholdAndResetsTheCounter(): void
    {
        $lease = new BatchLease(['a', 'b', 'c', 'd'], renewEveryMessages: 3, renewIntervalSeconds: 3600.0);

        self::assertFalse($lease->recordSuccessfulSend());
        self::assertFalse($lease->recordSuccessfulSend());
        self::assertTrue($lease->recordSuccessfulSend());  // 3rd send → renew
        self::assertFalse($lease->recordSuccessfulSend()); // counter reset
        self::assertFalse($lease->recordSuccessfulSend());
        self::assertTrue($lease->recordSuccessfulSend());
    }

    public function testAdvanceShrinksThePendingSet(): void
    {
        $lease = new BatchLease(['a', 'b', 'c'], 50, 3600.0);

        self::assertSame(['a', 'b', 'c'], $lease->pendingIds());

        $lease->advance();
        $lease->advance();

        self::assertSame(['c'], $lease->pendingIds());
    }

    public function testRenewalFiresAtTheTimeThreshold(): void
    {
        $lease = new BatchLease(['a'], renewEveryMessages: 1000, renewIntervalSeconds: 0.1);

        usleep(120_000); // past the 0.1s interval

        self::assertTrue($lease->recordSuccessfulSend());
        self::assertFalse($lease->recordSuccessfulSend()); // clock reset
    }
}
