<?php

declare(strict_types=1);

namespace Supplier2Sim\Fixture;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Supplier2Sim\Support\Json;
use Throwable;

final class FixtureGenerator
{
    private const BATCH = 2000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function seed(int $hotels, int $roomsPerHotel, ?string $generatedAt = null): void
    {
        if ($hotels < 1) {
            throw new InvalidArgumentException('hotels must be >= 1');
        }
        if ($roomsPerHotel < 1) {
            throw new InvalidArgumentException('rooms-per-hotel must be >= 1');
        }

        $generatedAt ??= gmdate('Y-m-d\TH:i:s\Z');

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('TRUNCATE supplier2_hotels');
            $batch = [];
            for ($index = 1; $index <= $hotels; $index++) {
                $batch[] = Catalog::hotel($index, $roomsPerHotel);
                if (count($batch) === self::BATCH) {
                    $this->insertBatch($batch);
                    $batch = [];
                    $this->progress($index, $hotels);
                }
            }
            if ($batch !== []) {
                $this->insertBatch($batch);
            }

            $this->pdo->prepare(
                'INSERT INTO supplier2_meta (key, value) VALUES (:key, :value)
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value',
            )->execute(['key' => 'generated_at', 'value' => $generatedAt]);
            $this->pdo->exec("DELETE FROM supplier2_meta WHERE key = 'price_salt'");

            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function insertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $values = [];
        $params = [];
        foreach ($rows as $row) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?)';
            $updated = new DateTimeImmutable((string) $row['updated_at']);
            array_push(
                $params,
                $row['supplier_hotel_id'],
                $row['name'],
                $row['city'],
                $row['address'],
                $row['stars'],
                Json::encode($row['rooms']),
                $updated->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            );
        }

        $sql = 'INSERT INTO supplier2_hotels
                    (supplier_hotel_id, name, city, address, stars, rooms, updated_at)
                SELECT supplier_hotel_id, name, city, address, stars::smallint,
                       rooms::jsonb, updated_at::timestamptz
                FROM (VALUES ' . implode(', ', $values) . ')
                    AS v(supplier_hotel_id, name, city, address, stars, rooms, updated_at)
                ON CONFLICT (supplier_hotel_id) DO NOTHING';

        $this->pdo->prepare($sql)->execute($params);
    }

    private function progress(int $done, int $total): void
    {
        $stream = fopen('php://stderr', 'wb');
        if ($stream === false) {
            return;
        }
        fwrite($stream, "seeded {$done}/{$total}\n");
        fclose($stream);
    }
}
