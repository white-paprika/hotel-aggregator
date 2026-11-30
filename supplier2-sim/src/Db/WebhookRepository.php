<?php

declare(strict_types=1);

namespace Supplier2Sim\Db;

use PDO;
use Supplier2Sim\Support\Json;

final class WebhookRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function upsert(string $bookingRef, string $url, array $payload, int $dueAt, bool $delivered): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO supplier2_webhooks (booking_ref, url, payload, due_at, delivered)
             VALUES (:booking_ref, :url, :payload, :due_at, :delivered)
             ON CONFLICT (booking_ref) DO UPDATE SET
                url = EXCLUDED.url,
                payload = EXCLUDED.payload,
                due_at = EXCLUDED.due_at,
                delivered = EXCLUDED.delivered',
        );
        $statement->execute([
            'booking_ref' => $bookingRef,
            'url' => $url,
            'payload' => Json::encode($payload),
            'due_at' => $dueAt,
            'delivered' => $delivered ? 'true' : 'false',
        ]);
    }

    /**
     * @return list<array{booking_ref: string, url: string, payload: array<string, mixed>, due_at: int, delivered: bool}>
     */
    public function due(int $now): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM supplier2_webhooks WHERE delivered = false AND due_at <= :now ORDER BY due_at ASC',
        );
        $statement->execute(['now' => $now]);

        $rows = [];
        while ($row = $statement->fetch()) {
            $rows[] = [
                'booking_ref' => (string) $row['booking_ref'],
                'url' => (string) $row['url'],
                'payload' => json_decode((string) $row['payload'], true),
                'due_at' => (int) $row['due_at'],
                'delivered' => (bool) $row['delivered'],
            ];
        }

        return $rows;
    }

    public function markDelivered(string $bookingRef): void
    {
        $statement = $this->pdo->prepare('UPDATE supplier2_webhooks SET delivered = true WHERE booking_ref = :ref');
        $statement->execute(['ref' => $bookingRef]);
    }

    public function delete(string $bookingRef): void
    {
        $statement = $this->pdo->prepare('DELETE FROM supplier2_webhooks WHERE booking_ref = :ref');
        $statement->execute(['ref' => $bookingRef]);
    }

    public function pendingCount(): int
    {
        return (int) $this->pdo->query(
            'SELECT count(*) FROM supplier2_webhooks WHERE delivered = false',
        )->fetchColumn();
    }

    public function truncate(): void
    {
        $this->pdo->exec('TRUNCATE supplier2_webhooks');
    }
}
