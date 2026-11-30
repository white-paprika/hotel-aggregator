<?php

declare(strict_types=1);

namespace Supplier3Sim\Fixture;

use Supplier3Sim\Support\Determinism;
use Supplier3Sim\Support\Money;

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
        'Classic Room',
        'Executive Room',
        'Junior Suite',
        'Presidential Suite',
    ];

    /**
     * One hotel and its room types. The catalog is served through a scroll API
     * (no dump file). Prices are stored on the room types; there is no
     * regeneration/salt for Supplier 3.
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
            'name' => "Grand {$city}",
            'city' => $city,
            'address' => sprintf('%d %s Avenue', ($crc % 300) + 1, $city),
            'coordinates' => Determinism::coordinates($id),
            'stars' => Determinism::stars($id),
            'rooms' => $types,
            'updated_at' => Determinism::updatedAt($id)->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
