<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * No-op: the decode failure was already logged (with the body hash) by
 * {@see PoisonTolerantSerializer}. Returning normally acks the row so the
 * worker continues to the next message instead of crashing.
 */
#[AsMessageHandler]
final class PoisonMessageHandler
{
    public function __invoke(PoisonMessage $message): void
    {
    }
}
