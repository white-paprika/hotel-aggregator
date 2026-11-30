<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

/**
 * Port for the durable poisoned-message dead-letter store.
 */
interface PoisonedMessageQuarantineInterface
{
    public function record(string $body, string $headers, string $reason, string $bodyHash): string;
}
