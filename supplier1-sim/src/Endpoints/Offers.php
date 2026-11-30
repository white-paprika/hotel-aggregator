<?php

declare(strict_types=1);

namespace Supplier1Sim\Endpoints;

use DateTimeImmutable;
use Supplier1Sim\Db\BookingRepository;
use Supplier1Sim\Db\HotelRepository;
use Supplier1Sim\Http\HttpException;
use Supplier1Sim\Http\Input;
use Supplier1Sim\Http\Request;
use Supplier1Sim\Http\Response;
use Supplier1Sim\State\OfferStore;
use Supplier1Sim\State\Store;
use Supplier1Sim\Support\Clock;
use Supplier1Sim\Support\Dates;
use Supplier1Sim\Support\Determinism;
use Supplier1Sim\Support\Money;

final class Offers
{
    public function __construct(
        private readonly HotelRepository $hotels,
        private readonly BookingRepository $bookings,
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly OfferStore $offers,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(Request $request, array $params = []): Response
    {
        $this->store->increment('offers_requests');

        $payload = $request->json();
        foreach (['hotel_id', 'check_in', 'check_out', 'guests'] as $field) {
            if (!array_key_exists($field, $payload)) {
                throw new HttpException(400, 'INVALID_REQUEST', "Missing field: {$field}");
            }
        }

        $hotelId = Input::nonEmptyString($payload['hotel_id'], 'hotel_id');
        $checkIn = Input::day($payload['check_in'], 'check_in');
        $checkOut = Input::day($payload['check_out'], 'check_out');
        if ($checkOut <= $checkIn) {
            throw new HttpException(400, 'INVALID_REQUEST', 'check_out must be after check_in');
        }
        if (!is_int($payload['guests']) || $payload['guests'] < 1) {
            throw new HttpException(400, 'INVALID_REQUEST', 'guests must be an integer >= 1');
        }
        $guests = $payload['guests'];

        $hotel = $this->hotels->find($hotelId);
        if ($hotel === null) {
            throw new HttpException(404, 'HOTEL_NOT_FOUND', 'Hotel not found');
        }

        $nights = Dates::nights($checkIn, $checkOut);
        $now = $this->clock->now();
        $presented = [];

        foreach ($hotel['rooms'] as $room) {
            if (!is_array($room)) {
                continue;
            }
            $capacity = (int) ($room['capacity'] ?? 0);
            if ($capacity < $guests) {
                continue;
            }
            $roomId = (string) $room['supplier_room_id'];
            if ($this->bookings->anyLocked($roomId, $nights)) {
                continue;
            }

            $offer = $this->buildOffer($hotelId, $room, $guests, $checkIn, $checkOut, $nights, $now);
            $this->offers->put($offer);
            $presented[] = $this->present($offer);
        }

        return Response::json(200, ['offers' => $presented]);
    }

    /**
     * @param array<string, mixed> $room
     * @param list<string> $nights
     * @return array<string, mixed>
     */
    private function buildOffer(
        string $hotelId,
        array $room,
        int $guests,
        DateTimeImmutable $checkIn,
        DateTimeImmutable $checkOut,
        array $nights,
        int $now,
    ): array {
        $roomId = (string) $room['supplier_room_id'];
        $perNight = Determinism::pricePerNight($roomId);
        $freeUntil = $checkIn->modify('-1 day');

        return [
            'offer_id' => $this->newOfferId(),
            'hotel_id' => $hotelId,
            'room_id' => $roomId,
            'room_type_name' => (string) $room['room_type_name'],
            'capacity' => (int) $room['capacity'],
            'check_in' => $checkIn->format('Y-m-d'),
            'check_out' => $checkOut->format('Y-m-d'),
            'nights' => $nights,
            'guests' => $guests,
            'price_total' => Money::fromRubles($perNight * count($nights)),
            'price_per_night' => Money::fromRubles($perNight),
            'currency' => Money::CURRENCY,
            'expires_at' => $now + OfferStore::TTL_SECONDS,
            'created_at' => $now,
            'free_until_ts' => $freeUntil->getTimestamp(),
            'cancellation_policy' => [
                'type' => 'free_until',
                'free_until' => $freeUntil->format('Y-m-d\TH:i:s\Z'),
                'penalty_percent' => 0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    private function present(array $offer): array
    {
        return [
            'offer_id' => $offer['offer_id'],
            'hotel_id' => $offer['hotel_id'],
            'room_id' => $offer['room_id'],
            'room_type_name' => $offer['room_type_name'],
            'capacity' => $offer['capacity'],
            'check_in' => $offer['check_in'],
            'check_out' => $offer['check_out'],
            'guests' => $offer['guests'],
            'price_total' => $offer['price_total'],
            'price_per_night' => $offer['price_per_night'],
            'currency' => $offer['currency'],
            'expires_at' => Dates::iso($offer['expires_at']),
            'created_at' => Dates::iso($offer['created_at']),
            'cancellation_policy' => $offer['cancellation_policy'],
        ];
    }

    private function newOfferId(): string
    {
        do {
            $id = 'S1-OFFER-' . bin2hex(random_bytes(8));
        } while ($this->offers->find($id) !== null);

        return $id;
    }
}
