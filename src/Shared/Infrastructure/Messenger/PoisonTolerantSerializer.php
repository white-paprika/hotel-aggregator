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
 * it logs the poison and substitutes a {@see PoisonMessage} that the no-op
 * handler acks — draining the poisoned rows in a single worker run.
 */
final class PoisonTolerantSerializer implements SerializerInterface
{
    public function __construct(
        private readonly SerializerInterface $inner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        try {
            return $this->inner->decode($encodedEnvelope);
        } catch (MessageDecodingFailedException $e) {
            $body = $encodedEnvelope['body'] ?? '';
            $hash = substr(hash('sha256', is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR)), 0, 16);

            $this->logger->error('Poison message skipped: undecodable body', [
                'outcome' => 'poison',
                'body_hash' => $hash,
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
