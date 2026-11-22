<?php

declare(strict_types=1);

namespace App\CatalogFeature\Application\MessageHandler;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\CatalogFeature\Application\CanonicalHotelWriter;
use App\CatalogFeature\Domain\Exception\IngestionDataException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stage B entry point. The doctrine_transaction middleware wraps the call;
 * transient failures throw and are retried by the transport's retry strategy.
 * A domain/data-quality failure is permanent: it is logged and acked, never
 * retried (notes 03-step 1 — a business refusal is not retried).
 */
#[AsMessageHandler]
final class NormalizedHotelEventHandler
{
    public function __construct(
        private readonly CanonicalHotelWriter $writer,
        #[Autowire(service: 'monolog.logger.integration')]
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function __invoke(NormalizedHotelEvent $event): void
    {
        try {
            $this->writer->write($event);
        } catch (IngestionDataException $e) {
            // Deterministic failure: re-pulling won't change the supplier's data.
            // Ack (drop) and signal the gap — consistent with the adapter-level
            // "malformed record → count + skip + log" policy.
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
