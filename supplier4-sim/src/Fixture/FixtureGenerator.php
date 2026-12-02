<?php

declare(strict_types=1);

namespace Supplier4Sim\Fixture;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Supplier4Sim\Support\Json;
use Throwable;

final class FixtureGenerator
{
    /**
     * INSERT batches are bounded by BYTES, not rows: a batch of rich hotels
     * is tens of MiB of media text, and a 2000-row batch would be ~20 GiB.
     */
    private const MAX_BATCH_BYTES = 32 * 1024 * 1024;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function seed(int $hotels, int $roomsPerHotel): void
    {
        if ($hotels < 1) {
            throw new InvalidArgumentException('hotels must be >= 1');
        }
        if ($roomsPerHotel < 1) {
            throw new InvalidArgumentException('rooms-per-hotel must be >= 1');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('TRUNCATE supplier4_hotels');
            $batch = [];
            $batchBytes = 0;
            for ($index = 1; $index <= $hotels; $index++) {
                $row = Catalog::hotel($index, $roomsPerHotel);
                $batch[] = $row;
                $batchBytes += strlen((string) ($row['media'] ?? ''));
                if ($batchBytes >= self::MAX_BATCH_BYTES) {
                    $this->insertBatch($batch);
                    $batch = [];
                    $batchBytes = 0;
                    $this->progress($index, $hotels);
                }
            }
            if ($batch !== []) {
                $this->insertBatch($batch);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Replace the catalog with an explicit page of hotels. Used by tests that
     * need distinct updated_at values for the cursor.
     *
     * @param list<array<string, mixed>> $hotels
     */
    public function replace(array $hotels): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('TRUNCATE supplier4_hotels');
            $this->insertBatch($hotels);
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
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $updated = new DateTimeImmutable((string) $row['updated_at']);
            array_push(
                $params,
                $row['supplier_hotel_id'],
                $row['name'],
                $row['city'],
                $row['address'],
                $row['stars'],
                Json::encode($row['amenities']),
                Json::encode($row['rooms']),
                $row['media'] ?? null,
                $updated->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            );
        }

        $sql = 'INSERT INTO supplier4_hotels
                    (supplier_hotel_id, name, city, address, stars, amenities, rooms, media, updated_at)
                SELECT supplier_hotel_id, name, city, address, stars::smallint,
                       amenities::jsonb, rooms::jsonb, media, updated_at::timestamptz
                FROM (VALUES ' . implode(', ', $values) . ')
                    AS v(supplier_hotel_id, name, city, address, stars, amenities, rooms, media, updated_at)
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
