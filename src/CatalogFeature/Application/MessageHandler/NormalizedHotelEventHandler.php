<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Domain\Exception\InvalidCanonicalHotelDataException;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use App\CatalogFeature\Domain\Repository\IngestionInboxRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures throw and are retried by the transport's retry strategy.
 * A domain/data failure is terminal: R1 (transform before you mutate, see
 * CanonicalHotelWriter) guarantees validation failed BEFORE any write, so
 * the only rows that must survive it are the dedupe gate + the failure
 * record — written here, atomically, and acked (R3: the gate commits only
 * together with a final outcome). That queue separation IS the
 * classification (R4): everything in `failed` is transient and safe to replay.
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
        } catch (InvalidCanonicalHotelDataException $e) {
            // Terminal data failure: validation failed before any write, so
            // nothing was half-written. Record the dedupe gate + the failure
            // reason (they commit with the middleware's transaction), signal
            // it, ack it. Recovery is a fresh pull after the supplier fixes
            // the data (or our validation is corrected).
            $this->ingestionInboxRepository->tryConsume($event->messageId);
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
