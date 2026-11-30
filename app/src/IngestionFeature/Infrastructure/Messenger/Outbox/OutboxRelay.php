<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\IngestionFeature\Domain\Repository\ClaimedBatch;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;

/**
 * Transport adapter: outbox rows → the broker. The orchestrator only — claim,
 * publish, mark phases; per-row handling lives in OutboxMessagePublisher, the
 * lease in BatchLease, metrics in DrainMetrics. Three phases, no network call
 * inside a database transaction:
 *
 *   claim  (unclaimed or lease-expired rows + lease stamp, short transaction)
 *   publish each message outside any transaction (lease renewed mid-batch so
 *          a slow-but-healthy broker cannot outlive its own lease; a failed
 *          send is fail-fast and leaves the rows leased for the expiry reclaim)
 *   mark   ONLY the ids that were actually sent or dropped as corrupt — an
 *          unproven send must stay reclaimable
 *
 * Publish is at-least-once: anything re-sent after a crash or a lease expiry
 * is a duplicate the consumer's inbox gate absorbs. A cooperative stop
 * callback lets the caller break between sends (graceful shutdown mid-batch:
 * what was sent gets marked, the rest stays leased).
 */
final class OutboxRelay
{
    /**
     * @param UnitOfWorkInterface<ClaimedBatch> $unitOfWork
     */
    public function __construct(
        private readonly UnitOfWorkInterface       $unitOfWork,
        private readonly OutboxRepositoryInterface $outboxRepository,
        private readonly OutboxMessagePublisher    $publisher,
        private readonly DrainMetrics              $metrics,
        private readonly LoggerInterface           $integrationLogger,
        private readonly int                       $claimExpirySeconds,
        private readonly float                     $renewalIntervalSeconds,
    ) {
    }

    /**
     * @param null|\Closure(): bool $shouldStop cooperative stop check, asked
     *                                      between sends — when true, the batch
     *                                      ends gracefully
     */
    public function drain(int $limit, ?\Closure $shouldStop = null): DrainResult
    {
        $batch = $this->drainBatch($limit, $shouldStop);

        if ($batch->failed()) {
            // the exact DB step and reason arrive as data from the batch
            $this->integrationLogger->error('Relay drain failed; rows stay pending or leased', [
                'reason' => $batch->failureReason,
            ]);

            return DrainResult::failure($batch->failureReason ?? 'drain failed');
        }

        return DrainResult::of($batch->claimed, $batch->sent, $batch->dropped, $batch->failed);
    }

    /**
     * @param null|\Closure(): bool $shouldStop
     */
    private function drainBatch(int $limit, ?\Closure $shouldStop): DrainBatchResult
    {
        try {
            $claimed = $this->claim($limit);
        } catch (\Throwable $e) {
            return DrainBatchResult::failure('claim: ' . $e->getMessage());
        }

        $items = $claimed->items;

        $lease = BatchLease::forItems($items, $this->renewalIntervalSeconds);

        $publishedIds = [];
        $sent = 0;
        $dropped = 0;
        $failed = false;

        foreach ($items as $item) {
            // graceful stop between sends: what was sent gets marked below,
            // the not-yet-attempted rows stay leased for the expiry reclaim
            if ($this->stopRequested($shouldStop)) {
                break;
            }

            $lease->untrack($item->id);
            $outcome = $this->publisher->publish($item);

            // fail-fast: the row (and the rest) stay leased — the expiry
            // reclaim picks them up later
            if ($outcome === PublishOutcome::Failed) {
                $failed = true;
                break;
            }

            if ($outcome === PublishOutcome::Dropped) {
                $publishedIds[] = $item->id;
                ++$dropped;
                continue;
            }

            $publishedIds[] = $item->id;
            ++$sent;

            try {
                $this->renewLeaseIfDue($lease);
            } catch (\Throwable $e) {
                return DrainBatchResult::failure('renew: ' . $e->getMessage());
            }
        }

        try {
            $this->markPublished($publishedIds);
        } catch (\Throwable $e) {
            return DrainBatchResult::failure('mark: ' . $e->getMessage());
        }

        $batch = DrainBatchResult::success(count($items), $claimed->reclaimed, $sent, $dropped, $failed);
        $this->metrics->report($batch);

        return $batch;
    }

    private function claim(int $limit): ClaimedBatch
    {
        return $this->unitOfWork->transactional(
            fn (): ClaimedBatch => $this->outboxRepository->claimLocked($limit, $this->claimExpirySeconds),
        );
    }

    /**
     * Lease renewal — insurance for a slow-but-healthy broker; a failed
     * renewal just lets the lease expire (overlap re-publish → duplicates
     * absorbed by the inbox)
     */
    private function renewLeaseIfDue(BatchLease $lease): void
    {
        if ($lease->isRenewalDue()) {
            $this->outboxRepository->renewClaim($lease->pendingIds());
            $lease->markRenewed();
        }
    }

    /**
     * @param list<string> $publishedIds
     */
    private function markPublished(array $publishedIds): void
    {
        if ($publishedIds !== []) {
            $this->outboxRepository->markPublished($publishedIds);
        }
    }

    private function stopRequested(?\Closure $shouldStop): bool
    {
        return $shouldStop !== null && $shouldStop();
    }
}
