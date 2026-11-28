<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Transport adapter: outbox rows → the broker. Three phases, no network call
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
    public function __construct(
        private readonly UnitOfWorkInterface       $unitOfWork,
        private readonly OutboxRepositoryInterface $outboxRepository,
        private readonly SenderInterface           $sender,
        private readonly LoggerInterface           $integrationLogger,
        private readonly CounterInterface          $counter,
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

            return DrainResult::failure($batch->failureReason);
        }

        return DrainResult::of($batch->claimed, $batch->sent, $batch->dropped, $batch->failed);
    }

    /**
     * @param null|\Closure(): bool $shouldStop
     */
    private function drainBatch(int $limit, ?\Closure $shouldStop): DrainBatchResult
    {
        try {
            $items = $this->claim($limit);
        } catch (\Throwable $e) {
            return DrainBatchResult::failure('claim: ' . $e->getMessage());
        }

        $lease = new BatchLease(
            array_map(static fn (OutboxItem $item): string => $item->id, $items),
            $this->renewalIntervalSeconds,
        );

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
            $outcome = $this->publishOne($item);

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

        $batch = DrainBatchResult::success(count($items), $sent, $dropped, $failed);
        $this->emitMetrics($batch);

        return $batch;
    }

    private function claim(int $limit): array
    {
        return $this->unitOfWork->transactional(
            fn (): array => $this->outboxRepository->claimLocked($limit, $this->claimExpirySeconds),
        );
    }

    private function publishOne(OutboxItem $item): PublishOutcome
    {
        $decoded = $this->decodeMessage($item);

        if ($decoded->isCorrupt()) {
            // permanent drop: the decision and its signal live HERE, not in decode
            $this->logDropped($item, $decoded);

            return PublishOutcome::Dropped;
        }

        try {
            $this->sender->send(new Envelope($decoded->message));
        } catch (\Throwable $e) {
            $this->integrationLogger->error('Relay publish failed; row stays claimed', [
                'outbox_id' => $item->id,
                'reason' => $e->getMessage(),
            ]);

            return PublishOutcome::Failed;
        }

        return PublishOutcome::Sent;
    }

    /**
     * Pure classification: decodes the payload with a whitelist and validates
     * it. Corrupt verdicts are returned, not acted upon — the caller decides
     * (drop) and logs at the decision site.
     */
    private function decodeMessage(OutboxItem $item): DecodeResult
    {
        try {
            // Only classes of the event's object graph may be instantiated (the
            // event itself + its nested value objects, here DateTimeImmutable).
            // A new object-typed field on the event must be added here.
            $message = unserialize($item->payload, [
                'allowed_classes' => [NormalizedHotelEvent::class, \DateTimeImmutable::class],
            ]);
        } catch (\Throwable $e) {
            return DecodeResult::corrupt('cannot be decoded', $e->getMessage());
        }

        if (!$message instanceof NormalizedHotelEvent) {
            return DecodeResult::corrupt('is not a NormalizedHotelEvent');
        }

        return DecodeResult::message($message);
    }

    private function logDropped(OutboxItem $item, DecodeResult $decoded): void
    {
        $this->integrationLogger->error('Outbox payload dropped', [
            'outcome' => 'invalid_outbox_payload',
            'outbox_id' => $item->id,
            'problem' => $decoded->problem,
            'reason' => $decoded->reason,
        ]);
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

    private function emitMetrics(DrainBatchResult $batch): void
    {
        try {
            foreach ([
                'published' => $batch->sent,
                'dropped' => $batch->dropped,
                'failed' => (int) $batch->failed,
            ] as $name => $delta) {
                if ($delta > 0) {
                    $this->counter->increment('ingestion.relay.' . $name, $delta);
                }
            }
        } catch (\Throwable $e) {
            // observability must never masquerade as a drain failure: the
            // batch already committed — log it as what it is
            $this->integrationLogger->error('Relay metrics emission failed', [
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
