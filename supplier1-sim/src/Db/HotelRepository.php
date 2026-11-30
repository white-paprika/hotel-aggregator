<?php

declare(strict_types=1);

namespace Supplier1Sim\Db;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Supplier1Sim\Support\Determinism;

final class HotelRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT supplier_hotel_id, name, city, address, stars, amenities, rooms, updated_at
             FROM supplier1_hotels
             WHERE supplier_hotel_id = :id',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * One page, bounded by $limit. The caller streams the JSON lines; this
     * method only holds the page the SQL LIMIT already bounded.
     *
     * @return list<array<string, mixed>>
     */
    public function page(?DateTimeImmutable $since, int $limit): array
    {
        $limit = max(1, min(10000, $limit));
        $sql = 'SELECT supplier_hotel_id, name, city, address, stars, amenities, rooms, updated_at
                FROM supplier1_hotels';
        $params = [];
        if ($since !== null) {
            $sql .= ' WHERE updated_at > :since';
            $params['since'] = $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        }
        $sql .= ' ORDER BY updated_at ASC, supplier_hotel_id ASC LIMIT ' . $limit;

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        $rows = [];
        while ($row = $statement->fetch()) {
            $rows[] = $this->hydrate($row);
        }

        return $rows;
    }

    /**
     * Stamp a random ~5% of the catalog with $now so an incremental pull can see a delta.
     */
    public function touchRandom(DateTimeImmutable $now): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE supplier1_hotels SET updated_at = :now WHERE random() < 0.05',
        );
        $statement->execute([
            'now' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
        ]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $amenities = $this->jsonList($row['amenities']);
        $rooms = $this->jsonList($row['rooms']);
        $cleanRooms = [];
        foreach ($rooms as $room) {
            if (!is_array($room) || !isset($room['supplier_room_id'])) {
                continue;
            }
            $photos = [];
            foreach ($room['photos'] ?? [] as $photo) {
                $photos[] = (string) $photo;
            }
            $roomAmenities = [];
            foreach ($room['amenities'] ?? [] as $amenity) {
                $roomAmenities[] = (string) $amenity;
            }
            $cleanRooms[] = [
                'supplier_room_id' => (string) $room['supplier_room_id'],
                'room_type_name' => (string) ($room['room_type_name'] ?? ''),
                'capacity' => (int) ($room['capacity'] ?? 0),
                'photos' => $photos,
                'amenities' => $roomAmenities,
                'description' => (string) ($room['description'] ?? ''),
            ];
        }

        $updated = new DateTimeImmutable((string) $row['updated_at']);

        return [
            'supplier_hotel_id' => (string) $row['supplier_hotel_id'],
            'name' => (string) $row['name'],
            'city' => (string) $row['city'],
            'address' => (string) $row['address'],
            'coordinates' => Determinism::coordinates((string) $row['supplier_hotel_id']),
            'description' => Determinism::description((string) $row['city']),
            'check_in_time' => Determinism::CHECK_IN_TIME,
            'check_out_time' => Determinism::CHECK_OUT_TIME,
            'stars' => (int) $row['stars'],
            'amenities' => array_map('strval', $amenities),
            'photos' => Determinism::hotelPhotos((string) $row['supplier_hotel_id']),
            'rooms' => $cleanRooms,
            'updated_at' => $updated->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function jsonList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? array_values($decoded) : [];
        }
        if (is_array($value)) {
            return array_values($value);
        }

        return [];
    }
}
