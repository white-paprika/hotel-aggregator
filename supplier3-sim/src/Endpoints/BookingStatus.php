<?php

declare(strict_types=1);

namespace Supplier3Sim\Endpoints;

use Supplier3Sim\Db\BookingRepository;
use Supplier3Sim\Http\HttpException;
use Supplier3Sim\Http\Request;
use Supplier3Sim\Http\Response;
use Supplier3Sim\State\Store;
use Supplier3Sim\Support\Clock;
use Supplier3Sim\Support\Dates;

final class BookingStatus
{
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('status_requests');

        $bookingRef = $params['booking_ref'] ?? '';
        $booking = $this->bookings->find($bookingRef);
        if ($booking === null) {
            throw new HttpException(404, 'BOOKING_NOT_FOUND', 'Booking not found');
        }

        $now = $this->clock->now();

        if ($booking['status'] === 'pending') {
            $confirmAt = (int) $booking['created_at'] + $this->store->confirmAfterSeconds;
            if ($now >= $confirmAt) {
                $booking['status'] = $this->store->bookingReject ? 'rejected' : 'confirmed';
                $this->bookings->save($booking);
                if ($booking['status'] === 'rejected') {
                    $this->bookings->release($bookingRef);
                }
            }
        } elseif ($booking['status'] === 'cancel_pending') {
            $resolveAt = (int) $booking['cancel_requested_at'] + $this->store->confirmAfterSeconds;
            if ($now >= $resolveAt) {
                $booking['status'] = (string) $booking['cancel_result_status'];
                $this->bookings->save($booking);
                $this->bookings->release($bookingRef);
            }
        }

        $body = [
            'booking_ref' => $bookingRef,
            'status' => $booking['status'],
        ];

        if ($booking['status'] === 'confirmed' || $booking['status'] === 'rejected') {
            $body += [
                'hotel_id' => $booking['hotel_id'],
                'room_type' => $booking['room_type'],
                'check_in' => $booking['check_in'],
                'check_out' => $booking['check_out'],
                'nights' => $booking['nights'],
                'total_price' => $booking['total_price'],
                'price_per_night' => $booking['price_per_night'],
                'currency' => $booking['currency'],
                'cancellation_policy' => $booking['cancellation_policy'],
                'created_at' => Dates::iso((int) $booking['created_at']),
            ];
        } elseif ($booking['status'] === 'cancelled' || $booking['status'] === 'cancelled_with_penalty') {
            $body += [
                'cancelled_at' => Dates::iso((int) $booking['cancelled_at']),
                'penalty' => (string) $booking['penalty'],
            ];
        }

        return Response::json(200, $body);
    }
}
