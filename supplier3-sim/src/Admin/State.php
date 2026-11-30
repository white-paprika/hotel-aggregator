<?php

declare(strict_types=1);

namespace Supplier3Sim\Admin;

use Supplier3Sim\Db\BookingRepository;
use Supplier3Sim\Db\HotelRepository;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\IdempotencyStore;
use Supplier3Sim\State\Store;

final class State
{
    public function __construct(
        private readonly Store $store,
        private readonly IdempotencyStore $idempotency,
        private readonly HotelRepository $hotels,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        return Response::json(200, [
            'mode' => $this->store->mode,
            'latency_ms' => $this->store->latencyMs,
            'error_rate' => $this->store->errorRate,
            'cancel_reject' => $this->store->cancelReject,
            'booking_reject' => $this->store->bookingReject,
            'confirm_after_seconds' => $this->store->confirmAfterSeconds,
            'counters' => $this->store->counters,
            'active_idempotency_keys' => $this->idempotency->activeCount(),
            'active_bookings' => $this->bookings->countByStatus('confirmed'),
            'pending_bookings' => $this->bookings->countByStatus('pending'),
            'hotel_count' => $this->hotels->count(),
        ]);
    }
}
