<?php

declare(strict_types=1);

namespace Supplier3Sim\Endpoints;

use Supplier3Sim\Db\BookingRepository;
use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\IdempotencyStore;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\Clock;
use Supplier3Sim\Support\Money;
use Supplier3Sim\Support\Penalty;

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

        $payload = $request->json();
        $reason = $payload['reason'] ?? null;
        if (!is_string($reason) || !in_array($reason, self::REASONS, true)) {
            throw new HttpException(
                400,
                'INVALID_REQUEST',
                'reason must be one of: ' . implode(', ', self::REASONS),
            );
        }

        $bookingRef = $payload['booking_ref'] ?? null;
        if (!is_string($bookingRef) || $bookingRef === '') {
            throw new HttpException(400, 'INVALID_REQUEST', 'booking_ref must be a non-empty string');
        }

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

        $booking['status'] = 'cancel_pending';
        $booking['cancel_result_status'] = $finalStatus;
        $booking['cancel_requested_at'] = $now;
        $booking['cancelled_at'] = $now;
        $booking['penalty'] = $penalty;
        $this->bookings->save($booking);

        $body = [
            'booking_ref' => $bookingRef,
            'status' => 'cancel_pending',
        ];
        $this->idempotency->put('cancel:' . $key, 202, $body);

        return Response::json(202, $body);
    }
}
