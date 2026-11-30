<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\IngestionFeature\Domain\Repository\OutboxItem;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Handles one outbox row: decodes, validates, publishes. Every outcome is a
 * PublishOutcome value — the decision and its log line live at the same site,
 * never in the decoder.
 */
final class OutboxMessagePublisher
{
    public function __construct(
        private readonly OutboxPayloadDecoder $decoder,
        private readonly SenderInterface $sender,
        private readonly LoggerInterface $integrationLogger,
    ) {
    }

    public function publish(OutboxItem $item): PublishOutcome
    {
        $decoded = $this->decoder->decode($item->payload);

        if ($decoded->isCorrupt()) {
            // permanent drop — never retryable, signal it
            $this->integrationLogger->error('Outbox payload dropped', [
                'outcome' => 'invalid_outbox_payload',
                'outbox_id' => $item->id,
                'problem' => $decoded->problem,
                'reason' => $decoded->reason,
            ]);

            return PublishOutcome::Dropped;
        }

        $message = $decoded->message;
        if ($message === null) {
            // Decode verdicts are exclusive: a non-corrupt result always carries a message.
            $this->integrationLogger->error('Outbox payload dropped', [
                'outcome' => 'invalid_outbox_payload',
                'outbox_id' => $item->id,
                'problem' => 'missing_event',
            ]);

            return PublishOutcome::Dropped;
        }

        try {
            $this->sender->send(new Envelope($message));
        } catch (\Throwable $e) {
            $this->integrationLogger->error('Relay publish failed; row stays claimed', [
                'outbox_id' => $item->id,
                'reason' => $e->getMessage(),
            ]);

            return PublishOutcome::Failed;
        }

        return PublishOutcome::Sent;
    }
}
