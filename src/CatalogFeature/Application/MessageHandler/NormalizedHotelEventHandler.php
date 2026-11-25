<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\CanonicalWriteResult;
use App\CatalogFeature\Application\WriteOutcome;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use App\Shared\Domain\Port\CounterInterface;
use App\Shared\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The writer returns a CanonicalWriteResult: terminal
 * outcomes are persisted here (gate + failure record as one atomic pair),
 * everything else is a success or duplicate. Infrastructural failures (DB
 * down, locks) throw and are retried by the transport's retry strategy — the
 * writer never returns them as values. No try/catch: classification happened
 * inside the writer; this handler only applies the outcome it receives. Each
 * atomic unit owns its transaction explicitly (UnitOfWork port).
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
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
            WriteOutcome::Succeeded => $this->postProcessSucceeded($event),
            // Duplicate: the final outcome for this message already exists —
            // nothing to do, by design.
            WriteOutcome::Duplicate => null,
        };

        // ONE counting point: the outcome decides the metric, nothing else does.
        $this->counter->increment($this->metricFor($result));
    }

    /**
     * The outcome distribution PER DELIVERY, not per unique event: a redelivery
     * of a terminal outcome re-validates to Terminal and counts again here
     * (the durable record itself is gate-deduped). Duplicate counts exactly the
     * deliveries that found the gate already consumed.
     */
    private function metricFor(CanonicalWriteResult $result): string
    {
        return match ($result->outcome) {
            WriteOutcome::Succeeded => 'ingestion.write.succeeded',
            WriteOutcome::Duplicate => 'ingestion.write.duplicate',
            WriteOutcome::Terminal => 'ingestion.write.terminal.' . $result->kind->value,
        };
    }

    /**
     * Terminal postprocessing: the writer classified the outcome but consumed
     * no gate on this path, so the final outcome is persisted here. The gate
     * dedupes the failure record as well: only the delivery that claims the
     * gate records, so a redelivery after a committed terminal outcome no-ops.
     */
    private function postProcessTerminal(NormalizedHotelEvent $event, CanonicalWriteResult $result): void
    {
        // The gate + failure record are one atomic pair: a redelivery after a
        // committed terminal outcome claims the gate falsely and no-ops, and a
        // failure to write either rolls both back for the retry.
        $recorded = $this->unitOfWork->transactional(function () use ($event, $result): bool {
            if (!$this->ingestionInboxRepository->tryConsume($event->messageId)) {
                // The final outcome was already recorded by a previous delivery
                // (normal redelivery). Tripwire: if a future refactor ever lets a
                // terminal outcome reach here AFTER the gate was consumed in the
                // same run, this line makes the silent drop visible in the logs.
                $this->integrationLogger->info('Terminal outcome already recorded; redelivery no-op', [
                    'supplier_id' => $event->supplierCode,
                    'supplier_hotel_id' => $event->supplierHotelId,
                    'message_id' => $event->messageId,
                    'outcome' => 'terminal_already_recorded',
                ]);

                return false;
            }

            $this->ingestionFailureRepository->record(
                $event->messageId,
                $event->supplierCode,
                $event->supplierHotelId,
                $result->kind,
                $result->reason ?? '',
            );

            return true;
        });

        // Only a delivery that actually recorded the failure signals it as a
        // drop — a redelivery already logged its own no-op above.
        if ($recorded) {
            $this->integrationLogger->error('Invalid supplier data; event dropped', [
                'supplier_id' => $event->supplierCode,
                'supplier_hotel_id' => $event->supplierHotelId,
                'message_id' => $event->messageId,
                'outcome' => $result->kind->value,
                'reason' => $result->reason,
            ]);
        }
    }

    /**
     * Success postprocessing: the hotel is now canonical, so any previously
     * recorded failure for it is obsolete — mark it resolved. Deliberately
     * OUTSIDE the writer's transaction (a single autocommit UPDATE): if it
     * fails, the redelivery returns Duplicate and skips this step, so
     * resolution is eventual — it happens again on the next successful write
     * for this hotel. Nothing is lost, the row is merely stale-open until then.
     */
    private function postProcessSucceeded(NormalizedHotelEvent $event): void
    {
        $this->ingestionFailureRepository->markResolved($event->supplierCode, $event->supplierHotelId);
    }
}
