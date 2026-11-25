<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Application\CanonicalWriteResult;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures (anything the writer does not classify as terminal) throw
 * and are retried by the transport's retry strategy. The writer returns a
 * CanonicalWriteResult: terminal outcomes are recorded here (R3 — the gate
 * commits only together with a final outcome), everything else is a normal
 * success or duplicate. No try/catch: the classification already happened in
 * the writer, so the handler is a pure "apply the outcome" step (R4).
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
    public function __construct(
        private readonly CanonicalHotelWriter $writer,
        private readonly IngestionInboxRepositoryInterface $ingestionInboxRepository,
        private readonly IngestionFailureRepositoryInterface $ingestionFailureRepository,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function __invoke(NormalizedHotelEvent $event): void
    {
        $result = $this->writer->write($event);

        if ($result->isTerminal()) {
            $this->recordTerminalFailure($event, $result);

            return;
        }

        // success / duplicate: the writer already committed the final outcome
        // with the gate (R3), so the durable terminal record is obsolete —
        // resolve any open failure for this hotel in the same transaction.
        // transient failures never reach this branch: they throw and are
        // retried by the transport's retry strategy (not a value we handle)
        $this->ingestionFailureRepository->markResolved($event->supplierCode, $event->supplierHotelId);
    }

    /**
     * Terminal postprocessing (R3/R4): the writer classified the outcome and
     * did not consume the gate on this path, so the final outcome is persisted
     * here. The gate dedupes the failure record too: only the delivery that
     * claims the gate records, so a redelivery after a committed terminal
     * outcome no-ops.
     */
    private function recordTerminalFailure(NormalizedHotelEvent $event, CanonicalWriteResult $result): void
    {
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

            return;
        }

        $this->ingestionFailureRepository->record(
            $event->messageId,
            $event->supplierCode,
            $event->supplierHotelId,
            $result->kind,
            $result->reason ?? '',
        );

        $this->integrationLogger->error('Invalid supplier data; event dropped', [
            'supplier_id' => $event->supplierCode,
            'supplier_hotel_id' => $event->supplierHotelId,
            'message_id' => $event->messageId,
            'outcome' => $result->kind->value,
            'reason' => $result->reason,
        ]);
    }
}
