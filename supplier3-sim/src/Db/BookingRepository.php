<?php

declare(strict_types=1);

namespace Supplier3Sim\Db;

use PDO;
use Supplier3Sim\Support\Json;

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
        $statement = $this->pdo->prepare('SELECT * FROM supplier3_bookings WHERE booking_ref = :ref');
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
            'INSERT INTO supplier3_bookings
                (booking_ref, hotel_id, room_type, check_in, check_out, nights, guests,
                 total_price, price_per_night, currency, status, cancellation_policy,
                 free_until_ts, created_at, cancelled_at, penalty,
                 cancel_result_status, cancel_requested_at)
             VALUES
                (:booking_ref, :hotel_id, :room_type, :check_in, :check_out, :nights, :guests,
                 :total_price, :price_per_night, :currency, :status, :cancellation_policy,
                 :free_until_ts, :created_at, :cancelled_at, :penalty,
                 :cancel_result_status, :cancel_requested_at)
             ON CONFLICT (booking_ref) DO UPDATE SET
                status = EXCLUDED.status,
                cancelled_at = EXCLUDED.cancelled_at,
                penalty = EXCLUDED.penalty,
                cancel_result_status = EXCLUDED.cancel_result_status,
                cancel_requested_at = EXCLUDED.cancel_requested_at',
        );
        $statement->execute([
            'booking_ref' => (string) $booking['booking_ref'],
            'hotel_id' => (string) $booking['hotel_id'],
            'room_type' => (string) $booking['room_type'],
            'check_in' => (string) $booking['check_in'],
            'check_out' => (string) $booking['check_out'],
            'nights' => (int) $booking['nights'],
            'guests' => Json::encode($booking['guests']),
            'total_price' => (string) $booking['total_price'],
            'price_per_night' => (string) $booking['price_per_night'],
            'currency' => (string) $booking['currency'],
            'status' => (string) $booking['status'],
            'cancellation_policy' => Json::encode($booking['cancellation_policy']),
            'free_until_ts' => (int) $booking['free_until_ts'],
            'created_at' => (int) $booking['created_at'],
            'cancelled_at' => $booking['cancelled_at'] !== null ? (int) $booking['cancelled_at'] : null,
            'penalty' => $booking['penalty'] !== null ? (string) $booking['penalty'] : null,
            'cancel_result_status' => $booking['cancel_result_status'] ?? null,
            'cancel_requested_at' => isset($booking['cancel_requested_at']) ? (int) $booking['cancel_requested_at'] : null,
        ]);
    }

    public function countByStatus(string $status): int
    {
        $statement = $this->pdo->prepare('SELECT count(*) FROM supplier3_bookings WHERE status = :status');
        $statement->execute(['status' => $status]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<string> $dates
     */
    public function isFull(string $hotelId, string $roomType, array $dates, int $roomsCount): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT count(*) FROM supplier3_reservations
             WHERE hotel_id = :hotel_id AND room_type = :room_type AND date = :date',
        );
        foreach ($dates as $date) {
            $statement->execute(['hotel_id' => $hotelId, 'room_type' => $roomType, 'date' => $date]);
            if ((int) $statement->fetchColumn() >= $roomsCount) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $dates
     */
    public function acquire(string $hotelId, string $roomType, array $dates, string $bookingRef): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO supplier3_reservations (hotel_id, room_type, date, booking_ref)
             VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
        );
        foreach ($dates as $date) {
            $statement->execute([$hotelId, $roomType, $date, $bookingRef]);
        }
    }

    public function release(string $bookingRef): void
    {
        $statement = $this->pdo->prepare('DELETE FROM supplier3_reservations WHERE booking_ref = ?');
        $statement->execute([$bookingRef]);
    }

    public function truncate(): void
    {
        $this->pdo->exec('TRUNCATE supplier3_bookings, supplier3_reservations');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        return [
            'booking_ref' => (string) $row['booking_ref'],
            'hotel_id' => (string) $row['hotel_id'],
            'room_type' => (string) $row['room_type'],
            'check_in' => (string) $row['check_in'],
            'check_out' => (string) $row['check_out'],
            'nights' => (int) $row['nights'],
            'guests' => $this->json($row['guests']),
            'total_price' => (string) $row['total_price'],
            'price_per_night' => (string) $row['price_per_night'],
            'currency' => (string) $row['currency'],
            'status' => (string) $row['status'],
            'cancellation_policy' => $this->json($row['cancellation_policy']),
            'free_until_ts' => (int) $row['free_until_ts'],
            'created_at' => (int) $row['created_at'],
            'cancelled_at' => $row['cancelled_at'] !== null ? (int) $row['cancelled_at'] : null,
            'penalty' => $row['penalty'] !== null ? (string) $row['penalty'] : null,
            'cancel_result_status' => $row['cancel_result_status'] !== null ? (string) $row['cancel_result_status'] : null,
            'cancel_requested_at' => $row['cancel_requested_at'] !== null ? (int) $row['cancel_requested_at'] : null,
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
