<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

use RuntimeException;

final class HttpWebhookClient implements WebhookClient
{
    public function deliver(string $url, array $payload): void
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => Json::encode($payload),
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);

        $result = @file_get_contents($url, false, $context);
        if ($result === false) {
            throw new RuntimeException('Webhook delivery failed');
        }
    }
}
