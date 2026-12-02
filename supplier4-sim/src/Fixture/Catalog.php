<?php

declare(strict_types=1);

namespace Supplier4Sim\Fixture;

use Supplier4Sim\Support\Determinism;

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
        'Standard Double',
        'Superior Twin',
        'Deluxe King',
        'Family Suite',
    ];

    public const AMENITIES = [
        'wifi',
        'pool',
        'parking',
        'breakfast',
        'gym',
        'spa',
        'ac',
        'bar',
    ];

    /**
     * One hotel and its rooms. Rich hotels (every 10th) additionally carry a
     * 5-10 MiB `media` field — legitimately large records are S4's reason to
     * exist. No price fields — prices are derived at offer time (not part of
     * Phase B; booking endpoints are a documented follow-up).
     *
     * @return array<string, mixed>
     */
    public static function hotel(int $index, int $roomsPerHotel): array
    {
        $id = Determinism::hotelId($index);
        $city = self::CITIES[($index - 1) % count(self::CITIES)];
        $crc = Determinism::crc32u($id);

        $amenities = [];
        foreach (self::AMENITIES as $bit => $name) {
            if (($crc & (1 << $bit)) !== 0) {
                $amenities[] = $name;
            }
        }
        if ($amenities === []) {
            $amenities[] = 'wifi';
        }

        $rooms = [];
        for ($roomIndex = 0; $roomIndex < $roomsPerHotel; $roomIndex++) {
            $roomId = Determinism::roomId($index, $roomIndex);
            $roomCrc = Determinism::crc32u($roomId);
            $roomAmenities = [];
            foreach (self::AMENITIES as $bit => $name) {
                if (($roomCrc & (1 << $bit)) !== 0) {
                    $roomAmenities[] = $name;
                }
            }
            if ($roomAmenities === []) {
                $roomAmenities[] = 'wifi';
            }

            $rooms[] = [
                'supplier_room_id' => $roomId,
                'room_type_name' => self::ROOM_TYPES[$roomIndex % count(self::ROOM_TYPES)],
                'capacity' => Determinism::capacity($roomId),
                'photos' => ["https://cdn.supplier4.test/hotels/{$id}/{$roomId}.jpg"],
                'amenities' => $roomAmenities,
                'description' => "Room {$roomId} at {$id}",
            ];
        }

        $hotel = [
            'supplier_hotel_id' => $id,
            'name' => "Hotel {$index} {$city}",
            'city' => $city,
            'address' => sprintf('%d %s Street', ($crc % 200) + 1, $city),
            'coordinates' => Determinism::coordinates($id),
            'description' => Determinism::description($city),
            'check_in_time' => Determinism::CHECK_IN_TIME,
            'check_out_time' => Determinism::CHECK_OUT_TIME,
            'stars' => Determinism::stars($id),
            'amenities' => $amenities,
            'photos' => Determinism::hotelPhotos($id),
            'rooms' => $rooms,
            'updated_at' => Determinism::updatedAt($id)->format('Y-m-d\TH:i:s\Z'),
        ];

        if (Determinism::isRich($index)) {
            $hotel['media'] = Determinism::media($id);
        }

        return $hotel;
    }
}
