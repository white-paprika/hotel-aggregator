<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\E2E;

use Supplier2Sim\Support\Dates;
use Supplier2Sim\Support\Determinism;
use Supplier2Sim\Support\Money;

final class Supplier2ApiTest extends SimCase
{
    public function test_supplier2_no_realtime_lookup(): void
    {
        $this->h->call('GET', '/dump/hotels.xml');
        $this->book();

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(0, $state['counters']['offers_requests']);

        $this->assertError(
            $this->h->call('POST', '/api/offers', [
                'json' => [
                    'hotel_id' => 'S2-H-00001',
                    'check_in' => '2026-12-01',
                    'check_out' => '2026-12-05',
                    'guests' => 1,
                ],
            ]),
            404,
            'NOT_FOUND',
        );
    }

    public function test_dump_xml_streaming_does_not_oom(): void
    {
        $this->h->fixtures->seed(65000, 2, '2026-06-01T12:00:00Z');
        $response = $this->h->call('GET', '/dump/hotels.xml');
        self::assertSame(200, $response->status);

        $bytes = 0;
        ob_start(static function (string $chunk, int $phase) use (&$bytes): string {
            $bytes += strlen($chunk);

            return '';
        }, 65536);
        $response->emit();
        ob_end_clean();

        self::assertGreaterThan(50_000_000, $bytes, 'dump should be ~50 MB');
        self::assertLessThan(128 * 1024 * 1024, memory_get_peak_usage());
    }

    public function test_dump_rate_limit_10min_429(): void
    {
        $first = $this->h->call('GET', '/dump/hotels.xml');
        $second = $this->h->call('GET', '/dump/hotels.xml');

        self::assertSame(200, $first->status, $first->body());
        $this->assertError($second, 429, 'RATE_LIMITED');
        self::assertSame('600', $second->headers['Retry-After']);
        self::assertSame(1, $this->h->call('GET', '/admin/state')->decoded()['counters']['dump_requests']);

        $this->h->clock->advance(600);
        self::assertSame(200, $this->h->call('GET', '/dump/hotels.xml')->status);
    }

    public function test_dump_generated_at_matches_meta(): void
    {
        $dump = $this->h->call('GET', '/dump/hotels.xml');

        self::assertSame('2026-06-01T12:00:00Z', $this->hotels->generatedAt());
        self::assertSame($this->hotels->generatedAt(), $this->generatedAtFromXml($dump->body()));
    }

    public function test_booking_accepted_then_confirmed_via_webhook(): void
    {
        $booked = $this->book();
        self::assertSame(202, $booked->status, $booked->body());
        $booking = $booked->decoded();

        $perNight = Determinism::pricePerNight('S2-H-00001', 'Standard Twin');

        self::assertSame('pending', $booking['status']);
        self::assertSame('S2-H-00001', $booking['hotel_id']);
        self::assertSame('Standard Twin', $booking['room_type']);
        self::assertArrayNotHasKey('room_id', $booking);
        self::assertSame(4, $booking['nights']);
        self::assertSame('2026-06-01', $booking['check_in']);
        self::assertSame('2026-06-05', $booking['check_out']);
        self::assertStringStartsWith('S2-BK-', $booking['booking_ref']);
        self::assertSame('RUB', $booking['currency']);
        self::assertSame(Money::fromRubles($perNight), $booking['price_per_night']);
        self::assertSame(Money::fromRubles($perNight * 4), $booking['total_price']);
        self::assertSame('2026-05-31T00:00:00Z', $booking['cancellation_policy']['free_until']);

        self::assertCount(0, $this->webhooks->deliveries);

        $this->flushWebhooks();

        self::assertCount(1, $this->webhooks->deliveries);
        self::assertSame(
            'http://aggregator.test/internal/suppliers/supplier2/booking-status',
            $this->webhooks->deliveries[0]['url'],
        );
        $payload = $this->webhooks->deliveries[0]['payload'];
        self::assertSame('confirmed', $payload['status']);
        self::assertSame($booking['booking_ref'], $payload['booking_ref']);
        self::assertSame($booking['total_price'], $payload['total_price']);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(1, $state['active_bookings']);
        self::assertSame(0, $state['pending_bookings']);
        self::assertSame(0, $state['pending_webhooks']);
    }

    public function test_booking_without_idempotency_key_400(): void
    {
        $response = $this->h->call('POST', '/api/booking', [
            'json' => [
                'hotel_id' => 'S2-H-00001',
                'room_type' => 'Standard Twin',
                'nights' => 4,
                'guests' => [$this->guest()],
                'callback_url' => 'http://aggregator.test/hook',
            ],
        ]);

        $this->assertError($response, 400, 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_booking_missing_callback_url_400(): void
    {
        $response = $this->h->call('POST', '/api/booking', [
            'headers' => ['Idempotency-Key' => 'no-callback'],
            'json' => [
                'hotel_id' => 'S2-H-00001',
                'room_type' => 'Standard Twin',
                'nights' => 4,
                'guests' => [$this->guest()],
            ],
        ]);

        $this->assertError($response, 400, 'INVALID_REQUEST');
    }

    public function test_booking_invalid_callback_url_400(): void
    {
        $response = $this->h->call('POST', '/api/booking', [
            'headers' => ['Idempotency-Key' => 'bad-callback'],
            'json' => [
                'hotel_id' => 'S2-H-00001',
                'room_type' => 'Standard Twin',
                'nights' => 4,
                'guests' => [$this->guest()],
                'callback_url' => 'not-a-url',
            ],
        ]);

        $this->assertError($response, 400, 'INVALID_REQUEST');
    }

    public function test_booking_idempotent_replay(): void
    {
        $first = $this->book(key: 'book-once');
        $second = $this->book(key: 'book-once');

        self::assertSame(202, $first->status, $first->body());
        self::assertSame(200, $second->status, $second->body());
        self::assertSame($first->decoded()['booking_ref'], $second->decoded()['booking_ref']);
        self::assertSame($first->decoded()['status'], $second->decoded()['status']);
    }

    public function test_booking_invalid_nights_400(): void
    {
        $this->assertError($this->book(nights: 0), 400, 'INVALID_REQUEST');
    }

    public function test_booking_unknown_hotel_404(): void
    {
        $this->assertError($this->book(hotelId: 'S2-H-missing'), 404, 'HOTEL_NOT_FOUND');
    }

    public function test_booking_unknown_room_type_404(): void
    {
        $this->assertError($this->book(roomType: 'Nonexistent Suite'), 404, 'ROOM_TYPE_NOT_FOUND');
    }

    public function test_booking_capacity_exceeded_422(): void
    {
        $capacity = Determinism::capacity('S2-H-00001', 'Standard Twin');
        $guests = array_fill(0, $capacity + 1, $this->guest());

        $this->assertError($this->book(guests: $guests), 422, 'CAPACITY_EXCEEDED');
    }

    public function test_booking_room_unavailable_409(): void
    {
        $roomsCount = Determinism::roomsCount('S2-H-00001', 'Standard Twin');
        for ($i = 1; $i <= $roomsCount; $i++) {
            $response = $this->book(key: 'fill-' . $i);
            self::assertSame(202, $response->status, $response->body());
            $this->h->clock->advance(1);
        }

        $this->assertError($this->book(key: 'overflow'), 409, 'ROOM_UNAVAILABLE');
    }

    public function test_booking_price_drift_after_regenerate(): void
    {
        $roomType = 'Standard Twin';
        $dump1 = $this->h->call('GET', '/dump/hotels.xml');
        $p0 = $this->typePriceFromXml($dump1->body(), 'S2-H-00001', $roomType);

        $this->h->call('POST', '/admin/simulate', ['json' => ['regenerate_dump' => true]]);
        $this->h->clock->advance(600);
        self::assertSame(200, $this->h->call('GET', '/dump/hotels.xml')->status);

        $booked = $this->book(roomType: $roomType);
        $p1 = $booked->decoded()['price_per_night'];

        self::assertNotSame($p0, $p1);
        $salt = Dates::iso($this->h->clock->now());
        self::assertSame(Money::fromRubles(Determinism::pricePerNight('S2-H-00001', $roomType, $salt)), $p1);
    }

    public function test_booking_rejected_via_admin_flag(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['booking_reject' => true]]);
        $booking = $this->book()->decoded();
        self::assertSame('pending', $booking['status']);

        $this->flushWebhooks();

        self::assertCount(1, $this->webhooks->deliveries);
        self::assertSame('rejected', $this->webhooks->deliveries[0]['payload']['status']);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(0, $state['active_bookings']);
        self::assertSame(0, $state['pending_bookings']);

        $this->h->call('POST', '/admin/simulate', ['json' => ['booking_reject' => false]]);
        self::assertSame(202, $this->book(key: 'after-reject')->status);
    }

    public function test_webhook_lazy_delivery_respects_due_at(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['webhook_delay_seconds' => 60]]);
        $this->book();

        $this->flushWebhooks();
        self::assertCount(0, $this->webhooks->deliveries, 'webhook must not be delivered before due_at');

        $this->h->clock->advance(60);
        $this->flushWebhooks();
        self::assertCount(1, $this->webhooks->deliveries);
        self::assertSame('confirmed', $this->webhooks->deliveries[0]['payload']['status']);
    }

    public function test_cancel_pending_booking_drops_webhook(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['webhook_delay_seconds' => 60]]);
        $booking = $this->book()->decoded();

        $accepted = $this->cancel($booking['booking_ref']);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->h->clock->advance(60);
        $this->flushWebhooks();

        self::assertCount(1, $this->webhooks->deliveries, 'cancelling a pending booking must send exactly one (cancel) webhook');
        $payload = $this->webhooks->deliveries[0]['payload'];
        self::assertSame('cancelled', $payload['status']);
        self::assertSame('0.00', $payload['penalty']);
        self::assertSame($booking['booking_ref'], $payload['booking_ref']);

        self::assertSame(202, $this->book(key: 'after-cancel-pending')->status);
    }

    public function test_cancel_grace_zero_penalty(): void
    {
        $booking = $this->book()->decoded();
        $accepted = $this->cancel($booking['booking_ref']);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->flushWebhooks();

        self::assertCount(2, $this->webhooks->deliveries);
        self::assertSame('confirmed', $this->webhooks->deliveries[0]['payload']['status']);
        $cancelPayload = $this->webhooks->deliveries[1]['payload'];
        self::assertSame('cancelled', $cancelPayload['status']);
        self::assertSame('0.00', $cancelPayload['penalty']);

        self::assertSame(202, $this->book(key: 'after-cancel')->status);
    }

    public function test_cancel_after_grace_30pct(): void
    {
        $booking = $this->book()->decoded();
        $this->h->clock->advance(360);

        $accepted = $this->cancel($booking['booking_ref']);
        self::assertSame(202, $accepted->status, $accepted->body());
        self::assertSame('cancel_pending', $accepted->decoded()['status']);

        $this->flushWebhooks();
        $cancelPayload = $this->webhooks->deliveries[1]['payload'];
        self::assertSame('cancelled_with_penalty', $cancelPayload['status']);
        self::assertSame(Money::percent($booking['total_price'], 30), $cancelPayload['penalty']);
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
        self::assertSame('cancelled', $second->decoded()['status']);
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

        $this->assertError($this->h->call('GET', '/dump/hotels.xml'), 503, 'SUPPLIER_DOWN');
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
                'hotel_id' => 'S2-H-00001',
                'room_type' => 'Standard Twin',
                'nights' => 4,
                'guests' => [$this->guest()],
                'callback_url' => 'http://aggregator.test/hook',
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
        $this->h->call('POST', '/admin/simulate', ['json' => ['mode' => 'slow', 'latency_ms' => 0]]);
        self::assertSame(200, $this->h->call('GET', '/dump/hotels.xml')->status);

        $bookingRef = $this->book()->decoded()['booking_ref'];
        self::assertSame(202, $this->cancel($bookingRef)->status);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(1, $state['counters']['dump_requests']);
        self::assertSame(0, $state['counters']['offers_requests']);
        self::assertSame(1, $state['counters']['booking_requests']);
        self::assertSame(1, $state['counters']['cancel_requests']);
        self::assertSame('slow', $state['mode']);

        self::assertSame(200, $this->h->call('POST', '/admin/reset')->status);
        $after = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame('slow', $after['mode']);
        self::assertSame(0, $after['counters']['dump_requests']);
        self::assertSame(0, $after['counters']['booking_requests']);
        self::assertSame(0, $after['counters']['cancel_requests']);
        self::assertSame(0, $after['active_bookings']);
        self::assertSame(0, $after['pending_bookings']);
        self::assertSame(0, $after['active_idempotency_keys']);
    }

    public function test_auth_missing_token_401(): void
    {
        $missing = $this->h->call('POST', '/api/booking', [
            'auth' => false,
            'json' => [
                'hotel_id' => 'S2-H-00001',
                'room_type' => 'Standard Twin',
                'nights' => 4,
                'guests' => [$this->guest()],
                'callback_url' => 'http://aggregator.test/hook',
            ],
        ]);
        $this->assertError($missing, 401, 'UNAUTHORIZED');

        $wrong = $this->h->call('GET', '/dump/hotels.xml', [
            'headers' => ['Authorization' => 'Bearer no-such-token'],
            'auth' => false,
        ]);
        $this->assertError($wrong, 401, 'UNAUTHORIZED');
    }
}
