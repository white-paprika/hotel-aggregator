<?php

declare(strict_types=1);

namespace Supplier1Sim\Db;

use PDO;
use Supplier1Sim\Support\Json;

final class BookingRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $bookingRef): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM supplier1_bookings WHERE booking_ref = :ref');
        $statement->execute(['ref' => $bookingRef]);
        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * @param array<string, mixed> $booking
     */
    public function save(array $booking): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO supplier1_bookings
                (booking_ref, offer_id, hotel_id, room_id, guests, total_price, currency,
                 status, cancellation_policy, free_until_ts, created_at, cancelled_at, penalty)
             VALUES
                (:booking_ref, :offer_id, :hotel_id, :room_id, :guests, :total_price, :currency,
                 :status, :cancellation_policy, :free_until_ts, :created_at, :cancelled_at, :penalty)
             ON CONFLICT (booking_ref) DO UPDATE SET
                status = EXCLUDED.status,
                cancelled_at = EXCLUDED.cancelled_at,
                penalty = EXCLUDED.penalty',
        );
        $statement->execute([
            'booking_ref' => (string) $booking['booking_ref'],
            'offer_id' => (string) $booking['offer_id'],
            'hotel_id' => (string) $booking['hotel_id'],
            'room_id' => (string) $booking['room_id'],
            'guests' => Json::encode($booking['guests']),
            'total_price' => (string) $booking['total_price'],
            'currency' => (string) $booking['currency'],
            'status' => (string) $booking['status'],
            'cancellation_policy' => Json::encode($booking['cancellation_policy']),
            'free_until_ts' => (int) $booking['free_until_ts'],
            'created_at' => (int) $booking['created_at'],
            'cancelled_at' => $booking['cancelled_at'] !== null ? (int) $booking['cancelled_at'] : null,
            'penalty' => $booking['penalty'] !== null ? (string) $booking['penalty'] : null,
        ]);
    }

    public function confirmedCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT count(*) FROM supplier1_bookings WHERE status = 'confirmed'",
        )->fetchColumn();
    }

    /**
     * @param list<string> $dates
     */
    public function anyLocked(string $roomId, array $dates): bool
    {
        if ($dates === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($dates), '?'));
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM supplier1_reservations WHERE room_id = ? AND date IN ({$placeholders}) LIMIT 1",
        );
        $statement->execute(array_merge([$roomId], $dates));

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param list<string> $dates
     */
    public function acquire(string $roomId, array $dates, string $bookingRef): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO supplier1_reservations (room_id, date, booking_ref) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
        );
        foreach ($dates as $date) {
            $statement->execute([$roomId, $date, $bookingRef]);
        }
    }

    public function release(string $bookingRef): void
    {
        $statement = $this->pdo->prepare('DELETE FROM supplier1_reservations WHERE booking_ref = ?');
        $statement->execute([$bookingRef]);
    }

    public function truncate(): void
    {
        $this->pdo->exec('TRUNCATE supplier1_bookings, supplier1_reservations');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        return [
            'booking_ref' => (string) $row['booking_ref'],
            'offer_id' => (string) $row['offer_id'],
            'hotel_id' => (string) $row['hotel_id'],
            'room_id' => (string) $row['room_id'],
            'guests' => $this->json($row['guests']),
            'total_price' => (string) $row['total_price'],
            'currency' => (string) $row['currency'],
            'status' => (string) $row['status'],
            'cancellation_policy' => $this->json($row['cancellation_policy']),
            'free_until_ts' => (int) $row['free_until_ts'],
            'created_at' => (int) $row['created_at'],
            'cancelled_at' => $row['cancelled_at'] !== null ? (int) $row['cancelled_at'] : null,
            'penalty' => $row['penalty'] !== null ? (string) $row['penalty'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(mixed $value): array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
