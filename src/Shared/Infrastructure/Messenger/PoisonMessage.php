<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

/**
 * Marker message substituted for a body that could not be decoded (tampered,
 * truncated, unknown type). Produced only by {@see PoisonTolerantSerializer};
 * handled by a no-op handler so the row is acked instead of crashing the worker.
 */
final class PoisonMessage
{
    public function __construct(public readonly string $bodyHash)
    {
    }
}
