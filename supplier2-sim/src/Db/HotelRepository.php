<?php

declare(strict_types=1);

namespace Supplier2Sim\Db;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Supplier2Sim\Support\Determinism;
use Supplier2Sim\Support\Json;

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
             FROM supplier2_hotels
             WHERE supplier_hotel_id = :id',
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * Stream every hotel in a single pass, ordered by supplier_hotel_id, in
     * bounded batches so the caller never holds the whole catalog in memory.
     *
     * @param callable(array<string, mixed>): void $consumer
     */
    public function each(callable $consumer, int $batch = 1000): void
    {
        $batch = max(1, min(10000, $batch));
        $lastId = '';

        do {
            $statement = $this->pdo->prepare(
                'SELECT supplier_hotel_id, name, city, address, stars, rooms, updated_at
                 FROM supplier2_hotels
                 WHERE supplier_hotel_id > :last_id
                 ORDER BY supplier_hotel_id ASC
                 LIMIT ' . $batch,
            );
            $statement->execute(['last_id' => $lastId]);
            $rows = $statement->fetchAll();
            foreach ($rows as $row) {
                $consumer($this->hydrate($row));
            }

            if (count($rows) < $batch) {
                break;
            }

            $lastRow = $rows[array_key_last($rows)];
            $lastId = (string) $lastRow['supplier_hotel_id'];
        } while (true);
    }

    public function generatedAt(): ?string
    {
        $value = $this->meta('generated_at');

        return $value === null || $value === '' ? null : $value;
    }

    public function priceSalt(): ?string
    {
        $value = $this->meta('price_salt');

        return $value === null || $value === '' ? null : $value;
    }

    public function setGeneratedAt(string $iso): void
    {
        $this->upsertMeta('generated_at', $iso);
    }

    public function setPriceSalt(string $iso): void
    {
        $this->upsertMeta('price_salt', $iso);
    }

    public function clearPriceSalt(): void
    {
        $statement = $this->pdo->prepare("DELETE FROM supplier2_meta WHERE key = 'price_salt'");
        $statement->execute();
    }

    /**
     * Touch a random ~fraction of hotels: re-derive every room type's price with
     * the given salt and stamp updated_at. Returns how many hotels changed.
     */
    public function regenerate(float $fraction, string $salt, DateTimeImmutable $now): int
    {
        $fraction = max(0.0, min(1.0, $fraction));
        $statement = $this->pdo->prepare(
            'SELECT supplier_hotel_id, rooms
             FROM supplier2_hotels
             WHERE random() < :fraction',
        );
        $statement->execute(['fraction' => $fraction]);

        $changed = 0;
        $updated = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $update = $this->pdo->prepare(
            'UPDATE supplier2_hotels SET rooms = :rooms, updated_at = :updated_at
             WHERE supplier_hotel_id = :id',
        );

        while ($row = $statement->fetch()) {
            $hotelId = (string) $row['supplier_hotel_id'];
            $rooms = $this->jsonList($row['rooms']);
            foreach ($rooms as &$room) {
                if (!is_array($room) || !isset($room['room_type_name'])) {
                    continue;
                }
                $roomType = (string) $room['room_type_name'];
                $room['price_per_night'] = Determinism::pricePerNight($hotelId, $roomType, $salt) . '.00';
            }
            unset($room);

            $update->execute([
                'rooms' => Json::encode($rooms),
                'updated_at' => $updated,
                'id' => $hotelId,
            ]);
            $changed++;
        }

        return $changed;
    }

    private function meta(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value FROM supplier2_meta WHERE key = :key');
        $statement->execute(['key' => $key]);
        $row = $statement->fetch();

        return $row === false ? null : (string) $row['value'];
    }

    private function upsertMeta(string $key, string $value): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO supplier2_meta (key, value) VALUES (:key, :value)
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value',
        );
        $statement->execute(['key' => $key, 'value' => $value]);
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
