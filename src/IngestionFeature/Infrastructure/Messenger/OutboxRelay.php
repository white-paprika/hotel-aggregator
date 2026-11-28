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
    public function drain(int $limit, ?\Closure $shouldStop = null): int
    {
        try {
            return $this->drainBatch($limit, $shouldStop);
        } catch (\Throwable $e) {
            // DB failure in claim/renew/mark — nothing is lost: rows stay
            // pending or leased and are picked up again
            $this->integrationLogger->error('Relay drain failed', [
                'reason' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * @param null|\Closure(): bool $shouldStop
     */
    private function drainBatch(int $limit, ?\Closure $shouldStop): int
    {
        $items = $this->claim($limit);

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
            if ($shouldStop !== null && $shouldStop()) {
                break;
            }

            $lease->removePending($item->id);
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

            // Lease renewal — insurance for a slow-but-healthy broker; a
            // failed renewal just lets the lease expire (overlap re-publish →
            // duplicates absorbed by the inbox)
            if ($lease->isRenewalDue()) {
                $this->outboxRepository->renewClaim($lease->pendingIds());
                $lease->markRenewed();
            }
        }

        if ($publishedIds !== []) {
            $this->outboxRepository->markPublished($publishedIds);
        }

        if ($sent > 0) {
            $this->counter->increment('ingestion.relay.published', $sent);
        }
        if ($dropped > 0) {
            $this->counter->increment('ingestion.relay.dropped', $dropped);
        }
        if ($failed) {
            $this->counter->increment('ingestion.relay.failed');
        }

        return count($items);
    }

    private function claim(int $limit): array
    {
        return $this->unitOfWork->transactional(
            fn (): array => $this->outboxRepository->claimLocked($limit, $this->claimExpirySeconds),
        );
    }

    private function publishOne(OutboxItem $item): PublishOutcome
    {
        try {
            $message = $this->decode($item->payload);
        } catch (\Throwable $e) {
            $this->drop($item, 'cannot be decoded', $e->getMessage());

            return PublishOutcome::Dropped;
        }

        if (!$message instanceof NormalizedHotelEvent) {
            $this->drop($item, 'is not a NormalizedHotelEvent');

            return PublishOutcome::Dropped;
        }

        try {
            $this->sender->send(new Envelope($message));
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
     * Our own payload is corrupt — never retryable: signal it and treat the
     * row as done (marked, not sent).
     */
    private function drop(OutboxItem $item, string $problem, ?string $reason = null): void
    {
        $this->integrationLogger->error('Outbox payload dropped', [
            'outcome' => 'invalid_outbox_payload',
            'outbox_id' => $item->id,
            'problem' => $problem,
            'reason' => $reason,
        ]);
    }

    private function decode(string $payload): mixed
    {
        // Only classes of the event's object graph may be instantiated (the
        // event itself + its nested value objects, here DateTimeImmutable).
        // Anything else (foreign object, array, corrupt bytes) becomes an
        // incomplete class / false — the instanceof guard then takes the
        // drop path. A new object-typed field on the event must be added here.
        return unserialize($payload, [
            'allowed_classes' => [NormalizedHotelEvent::class, \DateTimeImmutable::class],
        ]);
    }
}
