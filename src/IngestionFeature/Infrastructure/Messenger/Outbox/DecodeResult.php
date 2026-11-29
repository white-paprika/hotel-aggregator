<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Messenger\Outbox;

use App\CatalogFeature\API\Event\NormalizedHotelEvent;

/**
 * Result of decoding one outbox payload: the validated event, or a permanent
 * corruption verdict (problem + optional reason). Pure classification — no
 * logging here; the caller decides how to react and logs at the decision site.
 */
final class DecodeResult
{
    private function __construct(
        public readonly ?NormalizedHotelEvent $message,
        public readonly ?string $problem,
        public readonly ?string $reason,
    ) {
    }

    public static function message(NormalizedHotelEvent $message): self
    {
        return new self($message, null, null);
    }

    public static function corrupt(string $problem, ?string $reason = null): self
    {
        return new self(null, $problem, $reason);
    }

    public function isCorrupt(): bool
    {
        return $this->message === null;
    }
}
