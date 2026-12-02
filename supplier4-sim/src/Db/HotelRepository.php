<?php

declare(strict_types=1);

namespace Supplier4Sim\Db;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Supplier4Sim\Support\Determinism;

final class HotelRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * One page, bounded by BOTH $limit rows and $maxBytes of media. Rich
     * hotels carry 5-10 MiB records, so the fetch itself must be incremental:
     * a server-side cursor (DECLARE + FETCH inside a transaction) keeps the
     * driver from materializing the whole result — a plain query with
     * LIMIT 1000 would buffer ~10 GiB in libpq before the first row was read.
     *
     * @return array{rows: list<array<string, mixed>>, full: bool}
     */
    public function page(?DateTimeImmutable $since, int $limit, int $maxBytes): array
    {
        $limit = max(1, min(10000, $limit));
        $sql = 'SELECT supplier_hotel_id, name, city, address, stars, amenities, rooms, media, updated_at
                FROM supplier4_hotels';
        $params = [];
        if ($since !== null) {
            $sql .= ' WHERE updated_at > :since';
            $params['since'] = $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        }
        $sql .= ' ORDER BY updated_at ASC, supplier_hotel_id ASC';

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare($sql, [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]);
            $statement->execute($params);

            $rows = [];
            $bytes = 0;
            $full = false;
            while ($row = $statement->fetch(PDO::FETCH_ASSOC, PDO::FETCH_ORI_NEXT)) {
                $hotel = $this->hydrate($row);
                $rows[] = $hotel;
                $bytes += strlen((string) ($hotel['media'] ?? ''));

                // full when the row LIMIT was reached OR the byte cap stopped
                // us early — either way there may be more rows after this page
                if (count($rows) >= $limit || $bytes >= $maxBytes) {
                    $full = true;
                    break;
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        return ['rows' => $rows, 'full' => $full];
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM supplier4_hotels')->fetchColumn();
    }

    /**
     * Stamp a random ~5% of the catalog with $now so an incremental pull can see a delta.
     */
    public function touchRandom(DateTimeImmutable $now): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE supplier4_hotels SET updated_at = :now WHERE random() < 0.05',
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

        $hotel = [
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

        // the media key is OMITTED for normal hotels — a `"media":null`
        // field on every record would break the aggregator's tiering
        // signal and bloat the dump
        if ($row['media'] !== null) {
            $hotel['media'] = (string) $row['media'];
        }

        return $hotel;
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
