<?php

declare(strict_types=1);

namespace Supplier1Sim\Admin;

use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\Store;

final class Simulate
{
    private const MODES = ['up', 'down', 'slow'];

    private const FIELDS = ['mode', 'latency_ms', 'error_rate', 'cancel_reject', 'mutate_dump'];

    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $payload = $request->json();
        $unknown = array_diff(array_keys($payload), self::FIELDS);
        if ($unknown !== []) {
            throw new HttpException(400, 'INVALID_REQUEST', 'Unknown fields: ' . implode(', ', $unknown));
        }

        if (array_key_exists('mode', $payload)) {
            if (!is_string($payload['mode']) || !in_array($payload['mode'], self::MODES, true)) {
                throw new HttpException(400, 'INVALID_REQUEST', 'mode must be up, down, or slow');
            }
            $this->store->mode = $payload['mode'];
        }

        if (array_key_exists('latency_ms', $payload)) {
            if (!is_int($payload['latency_ms']) || $payload['latency_ms'] < 0) {
                throw new HttpException(400, 'INVALID_REQUEST', 'latency_ms must be an integer >= 0');
            }
            $this->store->latencyMs = $payload['latency_ms'];
        }

        if (array_key_exists('error_rate', $payload)) {
            $rate = $payload['error_rate'];
            if (!is_int($rate) && !is_float($rate)) {
                throw new HttpException(400, 'INVALID_REQUEST', 'error_rate must be a number between 0 and 1');
            }
            if ($rate < 0 || $rate > 1) {
                throw new HttpException(400, 'INVALID_REQUEST', 'error_rate must be a number between 0 and 1');
            }
            $this->store->errorRate = (float) $rate;
        }

        if (array_key_exists('cancel_reject', $payload)) {
            if (!is_bool($payload['cancel_reject'])) {
                throw new HttpException(400, 'INVALID_REQUEST', 'cancel_reject must be a boolean');
            }
            $this->store->cancelReject = $payload['cancel_reject'];
        }

        if (array_key_exists('mutate_dump', $payload)) {
            if (!is_bool($payload['mutate_dump'])) {
                throw new HttpException(400, 'INVALID_REQUEST', 'mutate_dump must be a boolean');
            }
            $this->store->mutateDump = $payload['mutate_dump'];
        }

        return Response::json(200, ['ok' => true]);
    }
}
