<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * The outbox relay: claims pending rows (FOR UPDATE SKIP LOCKED, one short
 * transaction), publishes each payload to the broker, and marks it published.
 * Publish is at-least-once: a crash between publish and mark re-publishes the
 * same row, and the consumer's inbox absorbs the duplicate.
 */
final class OutboxRelay
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly SenderInterface $sender,
        #[Autowire(service: 'monolog.logger.integration')]
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function drain(int $limit): int
    {
        try {
            return $this->entityManager->wrapInTransaction(function () use ($limit): int {
                $items = $this->outbox->claimLocked($limit);

                foreach ($items as $item) {
                    $message = unserialize($item->payload, ['allowed_classes' => true]);

                    if (!$message instanceof NormalizedHotelEvent) {
                        // our own payload is corrupt — never retryable, drop it with a signal
                        $this->integrationLogger->error('Outbox payload is not a NormalizedHotelEvent; dropping', [
                            'outcome' => 'invalid_outbox_payload',
                            'outbox_id' => $item->id,
                        ]);
                        $this->outbox->markPublished($item->id);
                        continue;
                    }

                    $this->sender->send(new Envelope($message));
                    $this->outbox->markPublished($item->id);
                }

                return count($items);
            });
        } catch (\Throwable $e) {
            // publish failure (broker down etc.) → rollback keeps rows pending; retry next loop
            $this->integrationLogger->error('Relay drain failed; rows stay pending', [
                'reason' => $e->getMessage(),
            ]);

            return 0;
        }
    }
}
