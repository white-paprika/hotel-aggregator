<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\CanonicalWriteResult;
use App\CatalogFeature\Application\WriteOutcome;
use App\CatalogFeature\Domain\Repository\InboxClaimResult;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Consumption entry point. The writer returns an outcome value: terminal outcomes
 * are persisted here (gate + failure record as one atomic pair); everything
 * else is a success or duplicate. Infrastructural failures throw and are
 * retried by the transport — the writer never returns them as values.
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
    /**
     * @param UnitOfWorkInterface<bool> $unitOfWork
     */
    public function __construct(
        private readonly CanonicalHotelWriter $writer,
        private readonly IngestionInboxRepositoryInterface $ingestionInboxRepository,
        private readonly IngestionFailureRepositoryInterface $ingestionFailureRepository,
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly CounterInterface $counter,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function __invoke(NormalizedHotelEvent $event): void
    {
        $result = $this->writer->write($event);

        match ($result->outcome) {
            WriteOutcome::Terminal => $this->postProcessTerminal($event, $result),
            // Succeeded and Duplicate both resolve stale failures: Duplicate
            // is the redelivery retry of a success whose resolution step may
            // have failed on the first delivery.
            WriteOutcome::Succeeded, WriteOutcome::Duplicate => $this->resolveStaleFailures($event),
        };

        // Single counting point: the outcome decides the metric.
        $this->counter->increment($this->metricFor($result));
    }

    /**
     * Counts DELIVERIES, not unique events: a redelivery of a terminal outcome
     * re-validates to Terminal and counts again (the durable record itself is
     * gate-deduped).
     */
    private function metricFor(CanonicalWriteResult $result): string
    {
        return match ($result->outcome) {
            WriteOutcome::Succeeded => 'ingestion.write.succeeded',
            WriteOutcome::Duplicate => 'ingestion.write.duplicate',
            WriteOutcome::Terminal => 'ingestion.write.terminal.' . $result->terminalKind()->value,
        };
    }

    /**
     * Terminal postprocessing. The gate dedupes the failure record too: only
     * the delivery that claims the gate records, so a redelivery after a
     * committed terminal outcome no-ops.
     */
    private function postProcessTerminal(NormalizedHotelEvent $event, CanonicalWriteResult $result): void
    {
        // Gate + failure record are one atomic pair: a failure to write either
        // rolls both back and the transport retries.
        $recorded = $this->unitOfWork->transactional(function () use ($event, $result): bool {
            if ($this->ingestionInboxRepository->claim($event->messageId) === InboxClaimResult::AlreadyClaimed) {
                return false;
            }

            $this->ingestionFailureRepository->record(
                $event->messageId,
                $event->supplierCode,
                $event->supplierHotelId,
                $result->terminalKind(),
                $result->reason ?? '',
                $event->updatedAt,
            );

            return true;
        });

        // Logging happens only after the transaction resolved — a rollback
        // must never leave a log line claiming something happened.
        if ($recorded) {
            $this->integrationLogger->error('Invalid supplier data; event dropped', [
                'supplier_id' => $event->supplierCode,
                'supplier_hotel_id' => $event->supplierHotelId,
                'message_id' => $event->messageId,
                'outcome' => $result->terminalKind()->value,
                'reason' => $result->reason,
            ]);
        } else {
            // Normal redelivery no-op. Tripwire: if a refactor ever lets a
            // terminal outcome reach here AFTER the gate was consumed in the
            // same run, this log is what makes the silent drop visible.
            $this->integrationLogger->info('Terminal outcome already recorded; redelivery no-op', [
                'supplier_id' => $event->supplierCode,
                'supplier_hotel_id' => $event->supplierHotelId,
                'message_id' => $event->messageId,
                'outcome' => 'terminal_already_recorded',
            ]);
        }
    }

    /**
     * Success/duplicate postprocessing: the hotel is canonical, so failures
     * about OLDER data are obsolete. Deliberately outside any transaction
     * (single autocommit UPDATE): if it fails, the redelivery arrives as
     * Duplicate and retries it here. The repository guards with the
     * supplier-timestamp comparison — a newer failure about newer data
     * survives an older success.
     */
    private function resolveStaleFailures(NormalizedHotelEvent $event): void
    {
        $this->ingestionFailureRepository->markResolved($event->supplierCode, $event->supplierHotelId, $event->updatedAt);
    }
}
