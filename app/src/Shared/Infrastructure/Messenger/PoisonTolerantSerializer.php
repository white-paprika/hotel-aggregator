<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Decorates the signing serializer (so valid messages are still signature-
 * verified) but catches decode failures. Instead of letting the exception
 * escape the Worker and crash `messenger:consume` (one crash per poisoned row),
 * it logs the poison, records it in the durable dead-letter quarantine, and
 * substitutes a {@see PoisonMessage} that the no-op handler acks.
 */
final class PoisonTolerantSerializer implements SerializerInterface
{
    public function __construct(
        private readonly SerializerInterface $inner,
        private readonly LoggerInterface $logger,
        private readonly PoisonedMessageQuarantineInterface $quarantine,
    ) {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        try {
            return $this->inner->decode($encodedEnvelope);
        } catch (MessageDecodingFailedException $e) {
            // The interface guarantees the body/headers shape; the transport
            // upholds it — decoding the poison uses that contract directly.
            $body = $encodedEnvelope['body'];
            $headers = json_encode($encodedEnvelope['headers'] ?? [], JSON_THROW_ON_ERROR);

            $hash = substr(hash('sha256', $body), 0, 16);

            $quarantineId = $this->quarantine->record($body, $headers, $e->getMessage(), $hash);

            $this->logger->error('Poison message quarantined: undecodable body', [
                'outcome' => 'poison',
                'body_hash' => $hash,
                'quarantine_id' => $quarantineId,
                'reason' => $e->getMessage(),
            ]);

            return new Envelope(new PoisonMessage($hash));
        }
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }
}
