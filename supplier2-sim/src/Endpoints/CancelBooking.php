<?php

declare(strict_types=1);

namespace Supplier2Sim\Endpoints;

use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Http\HttpException;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\State\IdempotencyStore;
use Supplier2Sim\State\Store;
use Supplier2Sim\State\WebhookDispatcher;
use Supplier2Sim\Support\Clock;
use Supplier2Sim\Support\Dates;
use Supplier2Sim\Support\Money;
use Supplier2Sim\Support\Penalty;

final class CancelBooking
{
    private const REASONS = [
        'price_changed',
        'client_requested',
        'saga_compensation',
    ];

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly IdempotencyStore $idempotency,
        private readonly Penalty $penalty,
        private readonly WebhookDispatcher $webhooks,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('cancel_requests');

        $key = trim((string) ($request->header('idempotency-key') ?? ''));
        if ($key === '') {
            throw new HttpException(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required');
        }

        $replay = $this->idempotency->get('cancel:' . $key);
        if ($replay !== null) {
            return Response::json($replay['status'], $replay['body']);
        }

        $reason = $request->query['reason'] ?? null;
        if (!is_string($reason) || !in_array($reason, self::REASONS, true)) {
            throw new HttpException(
                400,
                'INVALID_REQUEST',
                'reason query parameter must be one of: ' . implode(', ', self::REASONS),
            );
        }
        $callbackUrl = $this->callbackUrl($request->query['callback_url'] ?? null);

        $bookingRef = $params['booking_ref'] ?? '';
        $booking = $this->bookings->find($bookingRef);
        if ($booking === null) {
            throw new HttpException(404, 'BOOKING_NOT_FOUND', 'Booking not found');
        }
        if (in_array($booking['status'], ['cancelled', 'cancelled_with_penalty', 'rejected', 'cancel_pending'], true)) {
            throw new HttpException(409, 'ALREADY_CANCELLED', 'Booking already cancelled', [
                'booking_ref' => $bookingRef,
                'status' => $booking['status'],
            ]);
        }
        if ($this->store->cancelReject) {
            throw new HttpException(422, 'CANCELLATION_NOT_ALLOWED', 'Cancellation not allowed');
        }

        $now = $this->clock->now();

        if ($booking['status'] === 'pending') {
            $finalStatus = 'cancelled';
            $penalty = Money::fromRubles(0);
        } else {
            $assessed = $this->penalty->assess(
                $now,
                (int) $booking['created_at'],
                (int) $booking['free_until_ts'],
                (string) $booking['total_price'],
            );
            $finalStatus = $assessed['status'];
            $penalty = $assessed['penalty'];
        }

        if ($booking['status'] === 'pending') {
            $this->webhooks->cancel($bookingRef);
        }

        $booking['status'] = 'cancel_pending';
        $booking['cancelled_at'] = $now;
        $booking['penalty'] = $penalty;
        $this->bookings->save($booking);

        $this->webhooks->enqueue(
            $bookingRef,
            $callbackUrl,
            [
                'booking_ref' => $bookingRef,
                'status' => $finalStatus,
                'cancelled_at' => Dates::iso($now),
                'cancelled_at_ts' => $now,
                'penalty' => $penalty,
            ],
            $now + $this->store->webhookDelaySeconds,
        );

        $body = [
            'booking_ref' => $bookingRef,
            'status' => 'cancel_pending',
        ];
        $this->idempotency->put('cancel:' . $key, 202, $body);

        return Response::json(202, $body);
    }

    private function callbackUrl(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new HttpException(400, 'INVALID_REQUEST', 'callback_url must be a non-empty string');
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new HttpException(400, 'INVALID_REQUEST', 'callback_url must be an absolute http(s) URL');
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new HttpException(400, 'INVALID_REQUEST', 'callback_url must be an absolute http(s) URL');
        }

        return $value;
    }
}
