<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;
use App\IngestionFeature\Domain\Repository\OutboxRepositoryInterface;
use App\IngestionFeature\Domain\Repository\UnitOfWorkInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Transport adapter: outbox rows → the broker. Claims pending rows
 * (FOR UPDATE SKIP LOCKED, one short transaction), publishes each payload,
 * marks it published. Publish is at-least-once: a crash between publish and
 * mark re-publishes the same row, and the consumer's inbox absorbs the
 * duplicate.
 */
final class OutboxRelay
{
    public function __construct(
        private readonly UnitOfWorkInterface $unitOfWork,
        private readonly OutboxRepositoryInterface $outbox,
        #[Autowire(service: 'messenger.transport.ingestion')]
        private readonly SenderInterface $sender,
        #[Autowire(service: 'monolog.logger.integration')]
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function drain(int $limit): int
    {
        try {
            return $this->unitOfWork->transactional(function () use ($limit): int {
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
