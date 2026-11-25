<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Domain\Exception\TerminalIngestionFailureInterface;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures throw and are retried by the transport's retry strategy.
 * A terminal failure (R4: any TerminalIngestionFailureInterface) is never
 * retried: R1 (transform before you mutate, see CanonicalHotelWriter)
 * guarantees it was thrown BEFORE any write, so the only rows that must
 * survive it are the dedupe gate + the failure record — written here,
 * atomically, and acked (R3: the gate commits only together with a final
 * outcome). If a write in the catch itself throws, the middleware rolls both
 * back and the transport retries the whole handler — safe, because the gate
 * makes the terminal recording exactly-once.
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
        try {
            $this->writer->write($event);
        } catch (TerminalIngestionFailureInterface $e) {
            // The final outcome is terminal. The gate dedupes it too: only the
            // delivery that claims the gate records the failure — a redelivery
            // after a committed terminal outcome (or an ack loss) no-ops here.
            if (!$this->ingestionInboxRepository->tryConsume($event->messageId)) {
                return; // final outcome already recorded for this message
            }

            $this->ingestionFailureRepository->record(
                $event->messageId,
                $event->supplierCode,
                $event->supplierHotelId,
                $e->getMessage(),
            );

            $this->integrationLogger->error('Invalid supplier data; event dropped', [
                'supplier_id' => $event->supplierCode,
                'supplier_hotel_id' => $event->supplierHotelId,
                'message_id' => $event->messageId,
                'outcome' => 'invalid_data',
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
