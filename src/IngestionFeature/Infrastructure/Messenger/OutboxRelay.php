<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxItem;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Transport adapter: outbox rows → the broker. Three phases, no network call
 * inside a database transaction:
 *
 *   tx1  claim (unclaimed or lease-expired) + lease stamp → commit
 *   loop publish each message (lease renewed mid-batch so a slow-but-healthy
 *        broker cannot outlive its own lease); failures are fail-fast and
 *        leave the rows leased for the expiry reclaim
 *   tx2  mark published — ONLY the ids that were actually sent or dropped
 *        as corrupt (never blind batch marking: an unproven send must stay
 *        reclaimable)
 *
 * Publish is at-least-once: anything re-sent after a crash or a lease expiry
 * is a duplicate the consumer's inbox gate absorbs.
 */
final class OutboxRelay
{
    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly SenderInterface $sender,
        private readonly LoggerInterface $integrationLogger,
        private readonly int $claimExpirySeconds,
        private readonly int $renewalEveryMessages,
        private readonly float $renewalIntervalSeconds,
    ) {
    }

    public function drain(int $limit): int
    {
        try {
            return $this->doDrain($limit);
        } catch (\Throwable $e) {
            // DB failure in claim/renew/mark — nothing is lost: rows stay
            // pending or leased and are picked up again
            $this->integrationLogger->error('Relay drain failed', [
                'reason' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    private function doDrain(int $limit): int
    {
        $items = $this->unitOfWork->transactional(
            fn (): array => $this->outbox->claimLocked($limit, $this->claimExpirySeconds),
        );

        $marked = [];
        $pending = array_map(static fn (OutboxItem $item): string => $item->id, $items);
        $sinceRenewal = 0;
        $renewAt = microtime(true) + $this->renewalIntervalSeconds;

        foreach ($items as $item) {
            array_shift($pending);

            try {
                $message = $this->decode($item->payload);
            } catch (\Throwable $e) {
                $this->integrationLogger->error('Outbox payload cannot be decoded; dropping', [
                    'outcome' => 'invalid_outbox_payload',
                    'outbox_id' => $item->id,
                    'reason' => $e->getMessage(),
                ]);
                $marked[] = $item->id;
                continue;
            }

            if (!$message instanceof NormalizedHotelEvent) {
                // our own payload is corrupt — never retryable, drop it with a signal
                $this->integrationLogger->error('Outbox payload is not a NormalizedHotelEvent; dropping', [
                    'outcome' => 'invalid_outbox_payload',
                    'outbox_id' => $item->id,
                ]);
                $marked[] = $item->id;
                continue;
            }

            try {
                $this->sender->send(new Envelope($message));
            } catch (\Throwable $e) {
                // fail-fast: this row and the rest stay leased; the expiry
                // reclaim picks them up later
                $this->integrationLogger->error('Relay publish failed; row stays claimed', [
                    'outbox_id' => $item->id,
                    'reason' => $e->getMessage(),
                ]);
                break;
            }

            $marked[] = $item->id;

            // Lease renewal — insurance for a slow-but-healthy broker; in
            // normal operation a batch finishes far below the thresholds and
            // this never fires. A failed renewal just lets the lease expire
            // (overlap re-publish → duplicates absorbed by the inbox).
            if (++$sinceRenewal >= $this->renewalEveryMessages || microtime(true) >= $renewAt) {
                $this->outbox->renewClaim($pending);
                $sinceRenewal = 0;
                $renewAt = microtime(true) + $this->renewalIntervalSeconds;
            }
        }

        if ($marked !== []) {
            $this->outbox->markPublished($marked);
        }

        return count($items);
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
