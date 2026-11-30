<?php

declare(strict_types=1);

namespace Supplier1Sim\Endpoints;

use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Dates;
use Supplier1Sim\Support\Penalty;

final class CancelBooking
{
    private const REASONS = [
        'price_changed',
        'client_requested',
        'expired',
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

        $bookingRef = $params['booking_ref'] ?? '';
        $booking = $this->bookings->find($bookingRef);
        if ($booking === null) {
            throw new HttpException(404, 'BOOKING_NOT_FOUND', 'Booking not found');
        }
        if (str_starts_with((string) $booking['status'], 'cancelled')) {
            throw new HttpException(409, 'ALREADY_CANCELLED', 'Booking already cancelled', [
                'booking_ref' => $bookingRef,
                'status' => 'cancelled',
            ]);
        }
        if ($this->store->cancelReject) {
            throw new HttpException(422, 'CANCELLATION_NOT_ALLOWED', 'Cancellation not allowed');
        }

        $now = $this->clock->now();
        $assessed = $this->penalty->assess(
            $now,
            (int) $booking['created_at'],
            (int) $booking['free_until_ts'],
            (string) $booking['total_price'],
        );

        $booking['status'] = $assessed['status'];
        $booking['cancelled_at'] = $now;
        $booking['penalty'] = $assessed['penalty'];
        $this->bookings->save($booking);
        $this->bookings->release($bookingRef);

        $body = [
            'booking_ref' => $bookingRef,
            'status' => $assessed['status'],
            'cancelled_at' => Dates::iso($now),
            'penalty' => $assessed['penalty'],
        ];
        $this->idempotency->put('cancel:' . $key, 200, $body);

        return Response::json(200, $body);
    }
}
