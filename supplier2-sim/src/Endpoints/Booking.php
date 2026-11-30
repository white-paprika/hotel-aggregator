<?php

declare(strict_types=1);

namespace Supplier2Sim\Endpoints;

use DateTimeImmutable;
use DateTimeZone;
use Supplier2Sim\Db\BookingRepository;
use Supplier2Sim\Db\HotelRepository;
use Supplier2Sim\Http\HttpException;
use Supplier2Sim\Http\Input;
use Supplier2Sim\Http\Request;
use Supplier2Sim\Http\Response;
use Supplier2Sim\State\IdempotencyStore;
use Supplier2Sim\State\Store;
use Supplier2Sim\State\WebhookDispatcher;
use Supplier2Sim\Support\Clock;
use Supplier2Sim\Support\Dates;
use Supplier2Sim\Support\Determinism;
use Supplier2Sim\Support\Money;

final class Booking
{
    public function __construct(
        private readonly HotelRepository $hotels,
        private readonly BookingRepository $bookings,
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly IdempotencyStore $idempotency,
        private readonly WebhookDispatcher $webhooks,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('booking_requests');

        $key = trim((string) ($request->header('idempotency-key') ?? ''));
        if ($key === '') {
            throw new HttpException(400, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required');
        }

        $replay = $this->idempotency->get('booking:' . $key);
        if ($replay !== null) {
            return Response::json($replay['status'], $replay['body']);
        }

        $payload = $request->json();
        foreach (['hotel_id', 'room_type', 'nights', 'guests', 'callback_url'] as $field) {
            if (!array_key_exists($field, $payload)) {
                throw new HttpException(400, 'INVALID_REQUEST', "Missing field: {$field}");
            }
        }

        $hotelId = Input::nonEmptyString($payload['hotel_id'], 'hotel_id');
        $roomType = Input::nonEmptyString($payload['room_type'], 'room_type');
        $nights = $this->nights($payload['nights']);
        $guests = $this->guests($payload['guests']);
        $callbackUrl = $this->callbackUrl($payload['callback_url']);

        $hotel = $this->hotels->find($hotelId);
        if ($hotel === null) {
            throw new HttpException(404, 'HOTEL_NOT_FOUND', 'Hotel not found');
        }

        $type = $this->typeOf($hotel, $roomType);
        if ($type === null) {
            throw new HttpException(404, 'ROOM_TYPE_NOT_FOUND', 'Room type not found');
        }

        if (count($guests) > (int) $type['capacity']) {
            throw new HttpException(422, 'CAPACITY_EXCEEDED', 'Guest count exceeds room capacity');
        }

        $now = $this->clock->now();
        $checkIn = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0, 0);
        $checkOut = $checkIn->modify('+' . $nights . ' days');
        $nightDates = Dates::nights($checkIn, $checkOut);

        $roomsCount = (int) $type['rooms_count'];
        if ($this->bookings->isFull($hotelId, $roomType, $nightDates, $roomsCount)) {
            throw new HttpException(409, 'ROOM_UNAVAILABLE', 'Room unavailable for the requested dates');
        }

        $salt = $this->hotels->priceSalt();
        $pricePerNight = Determinism::pricePerNight($hotelId, $roomType, $salt);
        $totalPrice = Money::fromRubles($pricePerNight * $nights);

        $freeUntil = $checkIn->modify('-1 day');
        $cancellationPolicy = [
            'type' => 'free_until',
            'free_until' => $freeUntil->format('Y-m-d\TH:i:s\Z'),
            'penalty_percent' => 0,
        ];

        $bookingRef = $this->newBookingRef();
        $this->bookings->acquire($hotelId, $roomType, $nightDates, $bookingRef);

        $this->bookings->save([
            'booking_ref' => $bookingRef,
            'hotel_id' => $hotelId,
            'room_type' => $roomType,
            'check_in' => $checkIn->format('Y-m-d'),
            'check_out' => $checkOut->format('Y-m-d'),
            'nights' => $nights,
            'guests' => $guests,
            'total_price' => $totalPrice,
            'price_per_night' => Money::fromRubles($pricePerNight),
            'currency' => Money::CURRENCY,
            'status' => 'pending',
            'cancellation_policy' => $cancellationPolicy,
            'free_until_ts' => $freeUntil->getTimestamp(),
            'created_at' => $now,
            'cancelled_at' => null,
            'penalty' => null,
        ]);

        $details = [
            'booking_ref' => $bookingRef,
            'hotel_id' => $hotelId,
            'room_type' => $roomType,
            'check_in' => $checkIn->format('Y-m-d'),
            'check_out' => $checkOut->format('Y-m-d'),
            'nights' => $nights,
            'total_price' => $totalPrice,
            'price_per_night' => Money::fromRubles($pricePerNight),
            'currency' => Money::CURRENCY,
            'cancellation_policy' => $cancellationPolicy,
            'created_at' => Dates::iso($now),
        ];

        $finalStatus = $this->store->bookingReject ? 'rejected' : 'confirmed';
        $this->webhooks->enqueue(
            $bookingRef,
            $callbackUrl,
            ['status' => $finalStatus] + $details,
            $now + $this->store->webhookDelaySeconds,
        );

        $body = ['status' => 'pending'] + $details;
        $this->idempotency->put('booking:' . $key, 202, $body);

        return Response::json(202, $body);
    }

    private function nights(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new HttpException(400, 'INVALID_REQUEST', 'nights must be a positive integer');
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function guests(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new HttpException(400, 'INVALID_REQUEST', 'guests must be a non-empty list');
        }

        return $value;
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

    /**
     * @param array<string, mixed> $hotel
     * @return array<string, mixed>|null
     */
    private function typeOf(array $hotel, string $roomType): ?array
    {
        foreach ($hotel['rooms'] as $type) {
            if (($type['room_type_name'] ?? null) === $roomType) {
                return $type;
            }
        }

        return null;
    }

    private function newBookingRef(): string
    {
        do {
            $ref = 'S2-BK-' . bin2hex(random_bytes(6));
        } while ($this->bookings->find($ref) !== null);

        return $ref;
    }
}
