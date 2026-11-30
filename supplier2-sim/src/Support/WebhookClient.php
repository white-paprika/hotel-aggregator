<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

interface WebhookClient
{
    /**
     * @param array<string, mixed> $payload
     * @throws \RuntimeException when the delivery could not be completed
     */
    public function deliver(string $url, array $payload): void;
}
