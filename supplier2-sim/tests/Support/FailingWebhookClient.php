<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Support;

use RuntimeException;
use Supplier2Sim\Support\WebhookClient;

final class FailingWebhookClient implements WebhookClient
{
    public function deliver(string $url, array $payload): void
    {
        throw new RuntimeException('webhook target unreachable');
    }
}
