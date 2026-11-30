<?php

declare(strict_types=1);

namespace Supplier1Sim\Endpoints;

use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\IdempotencyStore;
use Supplier1Sim\State\OfferStore;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Dates;

final class Bookings
{
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly OfferStore $offers,
        private readonly IdempotencyStore $idempotency,
        private readonly BookingRepository $bookings,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('booking_requests');

        $key = $this->idempotencyKey($request);
        $replay = $this->idempotency->get('booking:' . $key);
        if ($replay !== null) {
            return Response::json($replay['status'], $replay['body']);
        }

        $payload = $request->json();
        if (!isset($payload['offer_id']) || !is_string($payload['offer_id']) || $payload['offer_id'] === '') {
            throw new HttpException(400, 'INVALID_REQUEST', 'offer_id must be a non-empty string');
        }
        $guests = $this->guests($payload['guests'] ?? null);

        $offer = $this->offers->find($payload['offer_id']);
        if ($offer === null) {
            throw new HttpException(404, 'OFFER_NOT_FOUND', 'Offer not found');
        }

        $now = $this->clock->now();
        if ($offer['expires_at'] < $now) {
            throw new HttpException(410, 'OFFER_EXPIRED', 'Offer expired');
        }
        if (count($guests) > $offer['capacity']) {
            throw new HttpException(422, 'CAPACITY_EXCEEDED', 'Guest count exceeds room capacity');
        }

        /** @var list<string> $nights */
        $nights = $offer['nights'];
        if ($this->bookings->anyLocked($offer['room_id'], $nights)) {
            throw new HttpException(409, 'OFFER_ALREADY_BOOKED', 'Offer already booked');
        }

        $bookingRef = $this->newBookingRef();
        $this->bookings->acquire($offer['room_id'], $nights, $bookingRef);

        $this->bookings->save([
            'booking_ref' => $bookingRef,
            'offer_id' => $offer['offer_id'],
            'hotel_id' => $offer['hotel_id'],
            'room_id' => $offer['room_id'],
            'guests' => $guests,
            'total_price' => $offer['price_total'],
            'currency' => $offer['currency'],
            'status' => 'confirmed',
            'cancellation_policy' => $offer['cancellation_policy'],
            'free_until_ts' => $offer['free_until_ts'],
            'created_at' => $now,
            'cancelled_at' => null,
            'penalty' => null,
        ]);

        $body = [
            'booking_ref' => $bookingRef,
            'status' => 'confirmed',
            'offer_id' => $offer['offer_id'],
            'total_price' => $offer['price_total'],
            'currency' => $offer['currency'],
            'cancellation_policy' => $offer['cancellation_policy'],
            'created_at' => Dates::iso($now),
        ];
        $this->idempotency->put('booking:' . $key, 201, $body);

        return Response::json(201, $body);
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) ($request->header('idempotency-key') ?? ''));
        if ($key === '') {
            throw new HttpException(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required');
        }

        return $key;
    }

    /**
     * @return list<array{first_name: string, last_name: string, passport: string}>
     */
    private function guests(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new HttpException(400, 'INVALID_REQUEST', 'guests must be a non-empty list');
        }

        $guests = [];
        foreach ($value as $guest) {
            if (!is_array($guest)) {
                throw new HttpException(400, 'INVALID_REQUEST', 'each guest must be an object');
            }
            $normalized = [];
            foreach (['first_name', 'last_name', 'passport'] as $field) {
                if (!isset($guest[$field]) || !is_string($guest[$field]) || $guest[$field] === '') {
                    throw new HttpException(400, 'INVALID_REQUEST', "guest {$field} must be a non-empty string");
                }
                $normalized[$field] = $guest[$field];
            }
            $guests[] = $normalized;
        }

        return $guests;
    }

    private function newBookingRef(): string
    {
        do {
            $id = 'S1-BK-' . bin2hex(random_bytes(6));
        } while ($this->bookings->find($id) !== null);

        return $id;
    }
}
