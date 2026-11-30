<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\E2E;

use Supplier3Sim\Support\Dates;
use Supplier3Sim\Support\Determinism;
use Supplier3Sim\Support\Money;

final class Supplier3ApiTest extends SimCase
{
    public function test_supplier3_no_realtime_lookup(): void
    {
        $this->h->call('GET', '/api/hotels');
        $this->book();

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(0, $state['counters']['offers_requests']);

        $this->assertError(
            $this->h->call('POST', '/api/offers', [
                'json' => [
                    'hotel_id' => 'S3-H-00001',
                    'check_in' => '2026-12-01',
                    'check_out' => '2026-12-05',
                    'guests' => 1,
                ],
            ]),
            404,
            'NOT_FOUND',
        );
    }

    public function test_scroll_catalog_pagination(): void
    {
        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $query = ['limit' => '10'];
            if ($cursor !== null) {
                $query['cursor'] = $cursor;
            }
            $response = $this->h->call('GET', '/api/hotels', ['query' => $query]);
            self::assertSame(200, $response->status, $response->body());

            $body = $response->decoded();
            foreach ($body['hotels'] as $hotel) {
                $seen[] = $hotel['supplier_hotel_id'];
            }

            if ($body['next_cursor'] !== null) {
                self::assertCount(10, $body['hotels']);
                $cursor = $body['next_cursor'];
                $this->h->clock->advance(60); // scroll cadence: 1 page request per minute
            } else {
                $cursor = null;
            }
            $pages++;
        } while ($cursor !== null && $pages < 10);

        self::assertSame(20, count($seen));
        self::assertSame(20, count(array_unique($seen)));
        self::assertSame('S3-H-00001', $seen[0]);
        self::assertSame('S3-H-00020', $seen[19]);
    }

    public function test_scroll_rate_limit_one_per_minute(): void
    {
        $response = $this->h->call('GET', '/api/hotels', ['query' => ['limit' => '1']]);
        self::assertSame(200, $response->status, $response->body());

        $limited = $this->h->call('GET', '/api/hotels', ['query' => ['limit' => '1']]);
        $this->assertError($limited, 429, 'RATE_LIMITED');
        self::assertSame('60', $limited->headers['Retry-After']);
    }

    public function test_booking_returns_202_pending(): void
    {
        $booked = $this->book();
        self::assertSame(202, $booked->status, $booked->body());
        $booking = $booked->decoded();

        $perNight = Determinism::pricePerNight('S3-H-00001', 'Classic Room');

        self::assertSame('pending', $booking['status']);
        self::assertSame('S3-H-00001', $booking['hotel_id']);
        self::assertSame('Classic Room', $booking['room_type']);
        self::assertArrayNotHasKey('room_id', $booking);
        self::assertSame(4, $booking['nights']);
        self::assertSame('2026-06-01', $booking['check_in']);
        self::assertSame('2026-06-05', $booking['check_out']);
        self::assertStringStartsWith('S3-BK-', $booking['booking_ref']);
        self::assertSame(Money::fromRubles($perNight), $booking['price_per_night']);
        self::assertSame(Money::fromRubles($perNight * 4), $booking['total_price']);
    }

    public function test_booking_status_pending_then_confirmed(): void
    {
        $bookingRef = $this->book()->decoded()['booking_ref'];

        $pending = $this->bookingStatus($bookingRef);
        self::assertSame(200, $pending->status, $pending->body());
        self::assertSame('pending', $pending->decoded()['status']);
        self::assertSame($bookingRef, $pending->decoded()['booking_ref']);

        $this->h->clock->advance(4);
        self::assertSame('pending', $this->bookingStatus($bookingRef)->decoded()['status']);

        $this->h->clock->advance(1);
        $confirmed = $this->bookingStatus($bookingRef);
        self::assertSame('confirmed', $confirmed->decoded()['status']);
        self::assertSame('Classic Room', $confirmed->decoded()['room_type']);
        self::assertSame(4, $confirmed->decoded()['nights']);
        self::assertArrayHasKey('total_price', $confirmed->decoded());

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(1, $state['active_bookings']);
        self::assertSame(0, $state['pending_bookings']);
    }

    public function test_booking_status_rejected_via_admin(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['booking_reject' => true]]);
        $bookingRef = $this->book()->decoded()['booking_ref'];

        $this->h->clock->advance(5);
        self::assertSame('rejected', $this->bookingStatus($bookingRef)->decoded()['status']);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(0, $state['active_bookings']);
        self::assertSame(0, $state['pending_bookings']);

        $this->h->call('POST', '/admin/simulate', ['json' => ['booking_reject' => false]]);
        self::assertSame(202, $this->book(key: 'after-reject')->status);
    }

    public function test_booking_status_unknown_404(): void
    {
        $this->assertError($this->bookingStatus('S3-BK-missing'), 404, 'BOOKING_NOT_FOUND');
    }

    public function test_booking_without_idempotency_key_400(): void
    {
        $response = $this->h->call('POST', '/api/booking', [
            'json' => [
                'hotel_id' => 'S3-H-00001',
                'room_type' => 'Classic Room',
                'nights' => 4,
                'guests' => [$this->guest()],
            ],
        ]);

        $this->assertError($response, 400, 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_booking_idempotent_replay(): void
    {
        $first = $this->book(key: 'book-once');
        $second = $this->book(key: 'book-once');

        self::assertSame(202, $first->status, $first->body());
        self::assertSame(200, $second->status, $second->body());
        self::assertSame($first->decoded()['booking_ref'], $second->decoded()['booking_ref']);
        self::assertSame('pending', $second->decoded()['status']);
    }

    public function test_booking_invalid_nights_400(): void
    {
        $this->assertError($this->book(nights: 0), 400, 'INVALID_REQUEST');
    }

    public function test_booking_unknown_hotel_404(): void
    {
        $this->assertError($this->book(hotelId: 'S3-H-missing'), 404, 'HOTEL_NOT_FOUND');
    }

    public function test_booking_unknown_room_type_404(): void
    {
        $this->assertError($this->book(roomType: 'Nonexistent Suite'), 404, 'ROOM_TYPE_NOT_FOUND');
    }

    public function test_booking_capacity_exceeded_422(): void
    {
        $capacity = Determinism::capacity('S3-H-00001', 'Classic Room');
        $guests = array_fill(0, $capacity + 1, $this->guest());

        $this->assertError($this->book(guests: $guests), 422, 'CAPACITY_EXCEEDED');
    }

    public function test_booking_room_unavailable_409(): void
    {
        $roomsCount = Determinism::roomsCount('S3-H-00001', 'Classic Room');
        for ($i = 1; $i <= $roomsCount; $i++) {
            $response = $this->book(key: 'fill-' . $i);
            self::assertSame(202, $response->status, $response->body());
            $this->h->clock->advance(1);
        }

        $this->assertError($this->book(key: 'overflow'), 409, 'ROOM_UNAVAILABLE');
    }

    public function test_cancel_pending_booking(): void
    {
        $bookingRef = $this->book()->decoded()['booking_ref'];

        $accepted = $this->cancel($bookingRef);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->h->clock->advance(5);
        $resolved = $this->bookingStatus($bookingRef);
        self::assertSame('cancelled', $resolved->decoded()['status']);
        self::assertSame('0.00', $resolved->decoded()['penalty']);

        self::assertSame(202, $this->book(key: 'after-cancel-pending')->status);
    }

    public function test_cancel_after_confirm_grace_zero_penalty(): void
    {
        $booking = $this->book()->decoded();
        $this->h->clock->advance(5);
        self::assertSame('confirmed', $this->bookingStatus($booking['booking_ref'])->decoded()['status']);

        $accepted = $this->cancel($booking['booking_ref']);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->h->clock->advance(5);
        $resolved = $this->bookingStatus($booking['booking_ref']);
        self::assertSame('cancelled', $resolved->decoded()['status']);
        self::assertSame('0.00', $resolved->decoded()['penalty']);

        self::assertSame(202, $this->book(key: 'after-cancel')->status);
    }

    public function test_cancel_after_confirm_30pct(): void
    {
        $booking = $this->book()->decoded();
        $this->h->clock->advance(5);
        self::assertSame('confirmed', $this->bookingStatus($booking['booking_ref'])->decoded()['status']);

        $this->h->clock->advance(360);
        $accepted = $this->cancel($booking['booking_ref']);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->h->clock->advance(5);
        $resolved = $this->bookingStatus($booking['booking_ref']);
        self::assertSame('cancelled_with_penalty', $resolved->decoded()['status']);
        self::assertSame(Money::percent($booking['total_price'], 30), $resolved->decoded()['penalty']);
    }

    public function test_cancel_twice_409(): void
    {
        $bookingRef = $this->book()->decoded()['booking_ref'];

        $first = $this->cancel($bookingRef, 'cancel-once');
        $replay = $this->cancel($bookingRef, 'cancel-once');
        $second = $this->cancel($bookingRef, 'cancel-again');

        self::assertSame(202, $first->status, $first->body());
        self::assertSame(200, $replay->status, $replay->body());
        self::assertSame($first->decoded(), $replay->decoded());
        $this->assertError($second, 409, 'ALREADY_CANCELLED');
        self::assertSame($bookingRef, $second->decoded()['booking_ref']);
    }

    public function test_cancel_reject_422(): void
    {
        $bookingRef = $this->book()->decoded()['booking_ref'];
        $this->h->call('POST', '/admin/simulate', ['json' => ['cancel_reject' => true]]);

        $this->assertError($this->cancel($bookingRef, 'reject-me'), 422, 'CANCELLATION_NOT_ALLOWED');

        $this->h->call('POST', '/admin/simulate', ['json' => ['cancel_reject' => false]]);
        self::assertSame(202, $this->cancel($bookingRef, 'allow-me')->status);
    }

    public function test_mode_down_503(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['mode' => 'down']]);

        $this->assertError($this->h->call('GET', '/api/hotels'), 503, 'SUPPLIER_DOWN');
        $this->assertError($this->book(), 503, 'SUPPLIER_DOWN');

        $state = $this->h->call('GET', '/admin/state', ['auth' => false]);
        self::assertSame(200, $state->status, $state->body());
        self::assertSame('down', $state->decoded()['mode']);
        self::assertSame(0, $state->decoded()['counters']['offers_requests']);
    }

    public function test_mode_slow_deadline_504(): void
    {
        $this->h->call('POST', '/admin/simulate', [
            'json' => ['mode' => 'slow', 'latency_ms' => 500],
        ]);

        $started = hrtime(true);
        $response = $this->h->call('POST', '/api/booking', [
            'headers' => ['X-Deadline-Ms' => '100', 'Idempotency-Key' => 'deadline-key'],
            'json' => [
                'hotel_id' => 'S3-H-00001',
                'room_type' => 'Classic Room',
                'nights' => 4,
                'guests' => [$this->guest()],
            ],
        ]);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        $this->assertError($response, 504, 'DEADLINE_EXCEEDED');
        self::assertGreaterThan(400, $elapsedMs);
    }

    public function test_error_rate_500(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['error_rate' => 1.0]]);

        $this->assertError($this->book(), 500, 'INTERNAL_ERROR');
        self::assertSame(200, $this->h->call('GET', '/admin/state')->status);
    }

    public function test_counters_reflect_calls(): void
    {
        self::assertSame(200, $this->h->call('GET', '/api/hotels', ['query' => ['limit' => '1']])->status);

        $bookingRef = $this->book()->decoded()['booking_ref'];
        self::assertSame(200, $this->bookingStatus($bookingRef)->status);
        self::assertSame(202, $this->cancel($bookingRef)->status);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(1, $state['counters']['scroll_requests']);
        self::assertSame(0, $state['counters']['offers_requests']);
        self::assertSame(1, $state['counters']['booking_requests']);
        self::assertSame(1, $state['counters']['status_requests']);
        self::assertSame(1, $state['counters']['cancel_requests']);
        self::assertSame(20, $state['hotel_count']);
    }

    public function test_auth_missing_token_401(): void
    {
        $missing = $this->h->call('POST', '/api/booking', [
            'auth' => false,
            'json' => [
                'hotel_id' => 'S3-H-00001',
                'room_type' => 'Classic Room',
                'nights' => 4,
                'guests' => [$this->guest()],
            ],
        ]);
        $this->assertError($missing, 401, 'UNAUTHORIZED');

        $wrong = $this->h->call('GET', '/api/hotels', [
            'headers' => ['Authorization' => 'Bearer no-such-token'],
            'auth' => false,
        ]);
        $this->assertError($wrong, 401, 'UNAUTHORIZED');
    }
}
