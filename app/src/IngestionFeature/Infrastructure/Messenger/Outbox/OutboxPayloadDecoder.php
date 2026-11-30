<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;

/**
 * Pure payload classification: decodes an outbox payload with a whitelist and
 * validates it. No logging, no side effects — the caller decides how to react.
 * The whitelist must cover the event's WHOLE object graph; a new object-typed
 * field on the event must be added here.
 */
final class OutboxPayloadDecoder
{
    public function __construct(private readonly int $maxPayloadBytes)
    {
    }

    public function decode(string $payload): DecodeResult
    {
        // a single fat row must not be allowed to blow the relay's memory:
        // the pull caps sizes, but outbox rows are DB data — guard anyway
        if (strlen($payload) > $this->maxPayloadBytes) {
            return DecodeResult::corrupt('payload exceeds size limit', (string) strlen($payload));
        }

        try {
            // @ suppresses unserialize warnings: corrupt bytes return false
            // (handled by the instanceof guard below) instead of polluting logs
            $message = @unserialize($payload, [
                'allowed_classes' => [NormalizedHotelEvent::class, \DateTimeImmutable::class],
            ]);
        } catch (\Throwable $e) {
            return DecodeResult::corrupt('cannot be decoded', $e->getMessage());
        }

        if (!$message instanceof NormalizedHotelEvent) {
            return DecodeResult::corrupt('is not a NormalizedHotelEvent');
        }

        return DecodeResult::message($message);
    }
}
