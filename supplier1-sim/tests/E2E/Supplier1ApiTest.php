<?php

declare(strict_types=1);

namespace Supplier1Sim\Tests\E2E;

use Supplier1Sim\Fixture\Catalog;
use Supplier1Sim\Support\Dates;
use Supplier1Sim\Support\Determinism;
use Supplier1Sim\Support\Money;

final class Supplier1ApiTest extends SimCase
{
    public function test_offers_empty_when_no_rooms(): void
    {
        $response = $this->offers(guests: 10);

        self::assertSame(200, $response->status, $response->body());
        self::assertSame(['offers' => []], $response->decoded());
    }

    public function test_offers_unknown_hotel_404(): void
    {
        $this->assertError($this->offers(hotelId: 'S1-H-missing'), 404, 'HOTEL_NOT_FOUND');
    }

    public function test_booking_happy_path(): void
    {
        $offers = $this->offers();
        self::assertSame(200, $offers->status, $offers->body());
        $list = $offers->decoded()['offers'];
        self::assertNotEmpty($list);

        $offer = $list[0];
        $perNight = Determinism::pricePerNight($offer['room_id']);
        self::assertSame(Money::fromRubles($perNight), $offer['price_per_night']);
        self::assertSame(Money::fromRubles($perNight * 4), $offer['price_total']);
        self::assertSame('RUB', $offer['currency']);
        self::assertSame('2026-11-30T00:00:00Z', $offer['cancellation_policy']['free_until']);
        self::assertSame(
            Dates::iso($this->h->clock->now() + 1800),
            $offer['expires_at'],
        );

        $booked = $this->book($offer['offer_id']);
        self::assertSame(201, $booked->status, $booked->body());
        $booking = $booked->decoded();
        self::assertSame('confirmed', $booking['status']);
        self::assertSame($offer['offer_id'], $booking['offer_id']);
        self::assertSame($offer['price_total'], $booking['total_price']);
        self::assertStringStartsWith('S1-BK-', $booking['booking_ref']);

        $again = $this->offers();
        $roomIds = array_column($again->decoded()['offers'], 'room_id');
        self::assertNotContains($offer['room_id'], $roomIds);
    }

    public function test_booking_without_idempotency_key_400(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $response = $this->h->call('POST', '/api/bookings', [
            'json' => [
                'offer_id' => $offer['offer_id'],
                'guests' => [$this->guest()],
            ],
        ]);

        $this->assertError($response, 400, 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_booking_idempotent_replay(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $first = $this->book($offer['offer_id'], 'book-once');
        $second = $this->book($offer['offer_id'], 'book-once');

        self::assertSame(201, $first->status, $first->body());
        self::assertSame(200, $second->status, $second->body());
        self::assertSame($first->decoded()['booking_ref'], $second->decoded()['booking_ref']);
        self::assertSame(1, $this->h->call('GET', '/admin/state')->decoded()['active_bookings']);
    }

    public function test_booking_expired_offer_410(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $this->h->clock->advance(1801);

        $this->assertError($this->book($offer['offer_id']), 410, 'OFFER_EXPIRED');
    }

    public function test_booking_double_book_409(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $first = $this->book($offer['offer_id'], 'book-a');
        self::assertSame(201, $first->status, $first->body());

        $this->assertError($this->book($offer['offer_id'], 'book-b'), 409, 'OFFER_ALREADY_BOOKED');
    }

    public function test_booking_capacity_exceeded_422(): void
    {
        $offer = $this->offers(guests: 1)->decoded()['offers'][0];
        $guests = [];
        for ($i = 0; $i < $offer['capacity'] + 1; $i++) {
            $guests[] = $this->guest('Guest' . $i);
        }

        $this->assertError($this->book($offer['offer_id'], guests: $guests), 422, 'CAPACITY_EXCEEDED');
    }

    public function test_cancel_grace_zero_penalty(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $booking = $this->book($offer['offer_id'])->decoded();
        $cancelled = $this->cancel($booking['booking_ref']);

        self::assertSame(200, $cancelled->status, $cancelled->body());
        self::assertSame('cancelled', $cancelled->decoded()['status']);
        self::assertSame('0.00', $cancelled->decoded()['penalty']);
        self::assertSame(Dates::iso($this->h->clock->now()), $cancelled->decoded()['cancelled_at']);

        $roomIds = array_column($this->offers()->decoded()['offers'], 'room_id');
        self::assertContains($offer['room_id'], $roomIds);
    }

    public function test_cancel_after_free_until_30pct(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $booking = $this->book($offer['offer_id'])->decoded();
        $this->h->clock->set((new \DateTimeImmutable('2026-12-01T00:00:00Z'))->getTimestamp());

        $cancelled = $this->cancel($booking['booking_ref']);
        self::assertSame(200, $cancelled->status, $cancelled->body());
        self::assertSame('cancelled_with_penalty', $cancelled->decoded()['status']);
        self::assertSame(Money::percent($offer['price_total'], 30), $cancelled->decoded()['penalty']);
    }

    public function test_cancel_twice_409(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $bookingRef = $this->book($offer['offer_id'])->decoded()['booking_ref'];

        $first = $this->cancel($bookingRef, 'cancel-once');
        $replay = $this->cancel($bookingRef, 'cancel-once');
        $second = $this->cancel($bookingRef, 'cancel-again');

        self::assertSame(200, $first->status, $first->body());
        self::assertSame(200, $replay->status, $replay->body());
        self::assertSame($first->decoded(), $replay->decoded());
        $this->assertError($second, 409, 'ALREADY_CANCELLED');
        self::assertSame($bookingRef, $second->decoded()['booking_ref']);
        self::assertSame('cancelled', $second->decoded()['status']);
    }

    public function test_cancel_reject_422(): void
    {
        $offer = $this->offers()->decoded()['offers'][0];
        $bookingRef = $this->book($offer['offer_id'])->decoded()['booking_ref'];
        $this->h->call('POST', '/admin/simulate', ['json' => ['cancel_reject' => true]]);

        $this->assertError($this->cancel($bookingRef, 'reject-me'), 422, 'CANCELLATION_NOT_ALLOWED');

        $this->h->call('POST', '/admin/simulate', ['json' => ['cancel_reject' => false]]);
        self::assertSame(200, $this->cancel($bookingRef, 'allow-me')->status);
    }

    public function test_mode_down_503(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['mode' => 'down']]);

        $this->assertError($this->offers(), 503, 'SUPPLIER_DOWN');
        $this->assertError($this->h->call('GET', '/dump/hotels.jsonl'), 503, 'SUPPLIER_DOWN');
        $this->assertError($this->h->call('GET', '/api/hotels/S1-H-000001'), 503, 'SUPPLIER_DOWN');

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

        $admin = $this->h->call('GET', '/admin/state', ['auth' => false]);
        self::assertSame(200, $admin->status, $admin->body());

        $started = hrtime(true);
        $response = $this->h->call('POST', '/api/offers', [
            'headers' => ['X-Deadline-Ms' => '100'],
            'json' => [
                'hotel_id' => 'S1-H-000001',
                'check_in' => '2026-12-01',
                'check_out' => '2026-12-05',
                'guests' => 1,
            ],
        ]);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        $this->assertError($response, 504, 'DEADLINE_EXCEEDED');
        self::assertGreaterThan(400, $elapsedMs);
    }

    public function test_error_rate_500(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['error_rate' => 1.0]]);

        $this->assertError($this->offers(), 500, 'INTERNAL_ERROR');
        self::assertSame(200, $this->h->call('GET', '/admin/state')->status);
    }

    public function test_dump_pagination_since(): void
    {
        $rows = [];
        for ($index = 1; $index <= 25; $index++) {
            $row = Catalog::hotel($index, 1);
            $row['updated_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime('2026-02-01T00:00:00Z') + $index);
            $rows[] = $row;
        }
        $this->h->fixtures->replace($rows);

        $seen = [];
        $since = null;
        $pages = 0;
        do {
            if ($pages > 0) {
                $this->h->clock->advance(1);
            }
            $query = ['limit' => '10'];
            if ($since !== null) {
                $query['since'] = $since;
            }
            $response = $this->h->call('GET', '/dump/hotels.jsonl', ['query' => $query]);
            self::assertSame(200, $response->status, $response->body());
            self::assertStringContainsString('application/x-ndjson', $response->headers['Content-Type']);

            $page = $this->ndjson($response);
            foreach ($page as $hotel) {
                self::assertStringNotContainsString('"price"', json_encode($hotel, JSON_THROW_ON_ERROR));
                if ($since !== null) {
                    self::assertGreaterThan($since, $hotel['updated_at']);
                }
                $seen[] = $hotel['supplier_hotel_id'];
            }

            $next = $response->headers['X-Next-Since'] ?? null;
            if ($next !== null) {
                self::assertCount(10, $page);
                self::assertSame($page[9]['updated_at'], $next);
                $since = $next;
            } else {
                self::assertLessThan(10, count($page));
                $since = null;
            }
            $pages++;
        } while ($since !== null && $pages < 10);

        self::assertSame(25, count($seen));
        self::assertSame(25, count(array_unique($seen)));
        self::assertSame('S1-H-000001', $seen[0]);
    }

    public function test_dump_incremental_mutate(): void
    {
        $this->h->fixtures->seed(400, 1);
        $first = $this->h->call('GET', '/dump/hotels.jsonl', ['query' => ['limit' => '10000']]);
        $original = $this->ndjson($first);
        self::assertCount(400, $original);
        $maxUpdated = $original[0]['updated_at'];
        foreach ($original as $hotel) {
            if ($hotel['updated_at'] > $maxUpdated) {
                $maxUpdated = $hotel['updated_at'];
            }
        }

        $this->h->clock->advance(1);
        $this->h->call('POST', '/admin/simulate', ['json' => ['mutate_dump' => true]]);
        $second = $this->h->call('GET', '/dump/hotels.jsonl', [
            'query' => ['since' => $maxUpdated, 'limit' => '10000'],
        ]);
        $changed = $this->ndjson($second);

        self::assertGreaterThan(0, count($changed));
        self::assertLessThan(400, count($changed));
        foreach ($changed as $hotel) {
            self::assertGreaterThan($maxUpdated, $hotel['updated_at']);
            self::assertSame(Dates::iso($this->h->clock->now()), $hotel['updated_at']);
        }
    }

    public function test_dump_rate_limit_429(): void
    {
        $first = $this->h->call('GET', '/dump/hotels.jsonl');
        $second = $this->h->call('GET', '/dump/hotels.jsonl');

        self::assertSame(200, $first->status, $first->body());
        $this->assertError($second, 429, 'RATE_LIMITED');
        self::assertSame('1', $second->headers['Retry-After']);
        self::assertSame(1, $this->h->call('GET', '/admin/state')->decoded()['counters']['dump_requests']);

        $this->h->clock->advance(1);
        self::assertSame(200, $this->h->call('GET', '/dump/hotels.jsonl')->status);
    }

    public function test_offers_rate_limit_20rps(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $response = $this->offers();
            self::assertSame(200, $response->status, $response->body());
        }

        $limited = $this->offers();
        $this->assertError($limited, 429, 'RATE_LIMITED');
        self::assertSame('1', $limited->headers['Retry-After']);
    }

    public function test_counters_reflect_calls(): void
    {
        $this->h->call('POST', '/admin/simulate', ['json' => ['mode' => 'slow', 'latency_ms' => 0]]);
        self::assertSame(200, $this->h->call('GET', '/dump/hotels.jsonl')->status);

        $offer = $this->offers()->decoded()['offers'][0];
        $bookingRef = $this->book($offer['offer_id'])->decoded()['booking_ref'];
        self::assertSame(200, $this->cancel($bookingRef)->status);

        $state = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame(1, $state['counters']['dump_requests']);
        self::assertSame(1, $state['counters']['offers_requests']);
        self::assertSame(1, $state['counters']['booking_requests']);
        self::assertSame(1, $state['counters']['cancel_requests']);
        self::assertSame('slow', $state['mode']);

        self::assertSame(200, $this->h->call('POST', '/admin/reset')->status);
        $after = $this->h->call('GET', '/admin/state')->decoded();
        self::assertSame('slow', $after['mode']);
        self::assertSame(0, $after['counters']['dump_requests']);
        self::assertSame(0, $after['counters']['offers_requests']);
        self::assertSame(0, $after['counters']['booking_requests']);
        self::assertSame(0, $after['counters']['cancel_requests']);
        self::assertSame(0, $after['active_offers']);
        self::assertSame(0, $after['active_bookings']);
        self::assertSame(0, $after['active_idempotency_keys']);
        self::assertSame(200, $this->h->call('GET', '/api/hotels/S1-H-000001')->status);
    }

    public function test_scroll_hotel_matches_dump_shape(): void
    {
        $response = $this->h->call('GET', '/api/hotels/S1-H-000001');
        self::assertSame(200, $response->status, $response->body());
        self::assertEquals(Catalog::hotel(1, 3), $response->decoded());
        self::assertStringNotContainsString('"price"', $response->body());

        $this->assertError($this->h->call('GET', '/api/hotels/S1-H-missing'), 404, 'HOTEL_NOT_FOUND');
    }

    public function test_auth_missing_token_401(): void
    {
        $missing = $this->h->call('POST', '/api/offers', [
            'auth' => false,
            'json' => [
                'hotel_id' => 'S1-H-000001',
                'check_in' => '2026-12-01',
                'check_out' => '2026-12-05',
                'guests' => 1,
            ],
        ]);
        $this->assertError($missing, 401, 'UNAUTHORIZED');

        $wrong = $this->h->call('GET', '/dump/hotels.jsonl', [
            'headers' => ['Authorization' => 'Bearer no-such-token'],
            'auth' => false,
        ]);
        $this->assertError($wrong, 401, 'UNAUTHORIZED');
        self::assertSame(0, $this->h->call('GET', '/admin/state', ['auth' => false])->decoded()['counters']['dump_requests']);
    }
}
