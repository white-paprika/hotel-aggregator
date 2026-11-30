<?php

declare(strict_types=1);

namespace Supplier2Sim\Fixture;

use Supplier2Sim\Support\Determinism;
use Supplier2Sim\Support\Money;

final class Catalog
{
    public const CITIES = [
        'Moscow',
        'Saint Petersburg',
        'Kazan',
        'Sochi',
        'Novosibirsk',
        'Yekaterinburg',
        'Kaliningrad',
        'Vladivostok',
        'Murmansk',
        'Irkutsk',
    ];

    public const ROOM_TYPES = [
        'Standard Twin',
        'Superior King',
        'Deluxe Suite',
        'Family Room',
    ];

    /**
     * One hotel and its room types. Supplier 2 has no per-room identity: the
     * dump lists room TYPES (type + price per night + how many physical rooms
     * of that type exist). Prices are stored here (no offers API, so the dump
     * carries prices). free_until is null until a booking fixes a check-in
     * date; the booking recomputes it.
     *
     * @return array<string, mixed>
     */
    public static function hotel(int $index, int $roomsPerHotel): array
    {
        $id = Determinism::hotelId($index);
        $city = self::CITIES[($index - 1) % count(self::CITIES)];
        $crc = Determinism::crc32u($id);

        $types = [];
        $typeCount = min($roomsPerHotel, count(self::ROOM_TYPES));
        for ($typeIndex = 0; $typeIndex < $typeCount; $typeIndex++) {
            $roomType = self::ROOM_TYPES[$typeIndex];
            $types[] = [
                'room_type_name' => $roomType,
                'capacity' => Determinism::capacity($id, $roomType),
                'rooms_count' => Determinism::roomsCount($id, $roomType),
                'price_per_night' => Money::fromRubles(Determinism::pricePerNight($id, $roomType)),
                'currency' => Money::CURRENCY,
                'cancellation_policy' => [
                    'type' => 'free_until',
                    'free_until' => null,
                    'penalty_percent' => 0,
                ],
            ];
        }

        return [
            'supplier_hotel_id' => $id,
            'name' => "Ibis {$city}",
            'city' => $city,
            'address' => sprintf('%d %s Street', ($crc % 200) + 1, $city),
            'coordinates' => Determinism::coordinates($id),
            'stars' => Determinism::stars($id),
            'rooms' => $types,
            'updated_at' => Determinism::updatedAt($id)->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
