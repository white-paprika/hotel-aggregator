<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Support;

use Supplier2Sim\Support\WebhookClient;

final class RecordingWebhookClient implements WebhookClient
{
    /** @var list<array{url: string, payload: array<string, mixed>}> */
    public array $deliveries = [];

    public function deliver(string $url, array $payload): void
    {
        $this->deliveries[] = ['url' => $url, 'payload' => $payload];
    }
}
