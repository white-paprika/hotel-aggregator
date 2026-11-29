<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Infrastructure\Messenger\Outbox\BatchLease;
use PHPUnit\Framework\TestCase;

final class BatchLeaseTest extends TestCase
{
    public function testRenewalFiresAtTheTimeThresholdAndResetsOnMarkRenewed(): void
    {
        $lease = BatchLease::forItems([new OutboxItem('a', ''), new OutboxItem('b', ''), new OutboxItem('c', '')], 0.1);

        self::assertFalse($lease->isRenewalDue());

        usleep(120_000); // past the 0.1s interval

        self::assertTrue($lease->isRenewalDue());

        $lease->markRenewed();
        self::assertFalse($lease->isRenewalDue()); // clock reset
    }

    public function testUntrackDropsExactlyTheGivenId(): void
    {
        $lease = BatchLease::forItems([new OutboxItem('a', ''), new OutboxItem('b', ''), new OutboxItem('c', '')], 3600.0);

        $lease->untrack('b');

        self::assertSame(['a', 'c'], $lease->pendingIds());

        $lease->untrack('a');
        $lease->untrack('c');

        self::assertSame([], $lease->pendingIds());
    }
}
