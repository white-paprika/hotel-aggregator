<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Domain\Exception\IngestionDataException;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures throw and are retried by the transport's retry strategy.
 * A domain/data failure is terminal: it is recorded durably (reason + ids),
 * logged, and acked — never retried, never in the Messenger `failed` queue.
 * That queue separation IS the classification: everything in `failed` is
 * transient and safe to replay.
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
    public function __construct(
        private readonly CanonicalHotelWriter $writer,
        private readonly IngestionFailureRepositoryInterface $failures,
        #[Autowire(service: 'monolog.logger.integration')]
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function __invoke(NormalizedHotelEvent $event): void
    {
        try {
            $this->writer->write($event);
        } catch (IngestionDataException $e) {
            // Terminal data failure: the supplier's data violates a canonical
            // invariant, re-processing cannot fix it. Record it durably, signal
            // it, ack it. Recovery is a fresh pull after the supplier fixes the
            // data (or our validation is corrected).
            $this->failures->record(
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
