<?php

declare(strict_types=1);

namespace Supplier3Sim\Db;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Supplier3Sim\Support\Determinism;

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
            'SELECT supplier_hotel_id, name, city, address, stars, rooms, updated_at
             FROM supplier3_hotels
             WHERE supplier_hotel_id = :id',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * One scroll page: hotels after the cursor, ordered by supplier_hotel_id.
     *
     * @return list<array<string, mixed>>
     */
    public function pageAfter(string $cursor, int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        $statement = $this->pdo->prepare(
            'SELECT supplier_hotel_id, name, city, address, stars, rooms, updated_at
             FROM supplier3_hotels
             WHERE supplier_hotel_id > :cursor
             ORDER BY supplier_hotel_id ASC
             LIMIT ' . $limit,
        );
        $statement->execute(['cursor' => $cursor]);

        $rows = [];
        while ($row = $statement->fetch()) {
            $rows[] = $this->hydrate($row);
        }

        return $rows;
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM supplier3_hotels')->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $rooms = $this->jsonList($row['rooms']);
        $cleanRooms = [];
        foreach ($rooms as $room) {
            if (!is_array($room) || !isset($room['room_type_name'])) {
                continue;
            }
            $policy = $room['cancellation_policy'] ?? [];
            $cleanRooms[] = [
                'room_type_name' => (string) $room['room_type_name'],
                'capacity' => (int) ($room['capacity'] ?? 0),
                'rooms_count' => (int) ($room['rooms_count'] ?? 1),
                'price_per_night' => (string) ($room['price_per_night'] ?? ''),
                'currency' => (string) ($room['currency'] ?? 'RUB'),
                'cancellation_policy' => [
                    'type' => (string) ($policy['type'] ?? 'free_until'),
                    'free_until' => isset($policy['free_until']) && $policy['free_until'] !== null
                        ? (string) $policy['free_until']
                        : null,
                    'penalty_percent' => (int) ($policy['penalty_percent'] ?? 0),
                ],
            ];
        }

        $updated = new DateTimeImmutable((string) $row['updated_at']);

        return [
            'supplier_hotel_id' => (string) $row['supplier_hotel_id'],
            'name' => (string) $row['name'],
            'city' => (string) $row['city'],
            'address' => (string) $row['address'],
            'coordinates' => Determinism::coordinates((string) $row['supplier_hotel_id']),
            'stars' => (int) $row['stars'],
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
