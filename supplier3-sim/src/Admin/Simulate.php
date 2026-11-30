<?php

declare(strict_types=1);

namespace Supplier3Sim\Admin;

use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\Store;

final class Simulate
{
    private const MODES = ['up', 'down', 'slow'];

    private const FIELDS = [
        'mode',
        'latency_ms',
        'error_rate',
        'cancel_reject',
        'booking_reject',
        'confirm_after_seconds',
    ];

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

        if (array_key_exists('booking_reject', $payload)) {
            if (!is_bool($payload['booking_reject'])) {
                throw new HttpException(400, 'INVALID_REQUEST', 'booking_reject must be a boolean');
            }
            $this->store->bookingReject = $payload['booking_reject'];
        }

        if (array_key_exists('confirm_after_seconds', $payload)) {
            if (!is_int($payload['confirm_after_seconds']) || $payload['confirm_after_seconds'] < 0) {
                throw new HttpException(400, 'INVALID_REQUEST', 'confirm_after_seconds must be an integer >= 0');
            }
            $this->store->confirmAfterSeconds = $payload['confirm_after_seconds'];
        }

        return Response::json(200, ['ok' => true]);
    }
}
