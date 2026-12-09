<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Exception\TerminalReason;
use App\CatalogFeature\Domain\Repository\IngestionFailureRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Doctrine implementation: raw SQL, flush-independent (same policy as the
 * other canonical repositories).
 */
final class DoctrineIngestionFailureRepository implements IngestionFailureRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function record(
        string $messageId,
        string $supplierCode,
        string $supplierHotelId,
        TerminalReason $kind,
        string $failureReason,
        \DateTimeImmutable $eventUpdatedAt,
    ): string {
        $id = (string) Uuid::v7();

        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
INSERT INTO ingestion_failures
    (id, message_id, supplier_code, supplier_hotel_id, failure_kind, failure_reason, occurred_at, event_updated_at)
VALUES
    (:id, :message_id, :supplier_code, :supplier_hotel_id, :failure_kind, :failure_reason, :occurred_at, :event_updated_at)
SQL,
            [
                'id' => $id,
                'message_id' => $messageId,
                'supplier_code' => $supplierCode,
                'supplier_hotel_id' => $supplierHotelId,
                'failure_kind' => $kind->value,
                'failure_reason' => $failureReason,
                'occurred_at' => $this->clock->now(),
                'event_updated_at' => $eventUpdatedAt,
            ],
            [
                'id' => Types::GUID,
                'message_id' => Types::GUID,
                'supplier_code' => Types::STRING,
                'supplier_hotel_id' => Types::STRING,
                'failure_kind' => Types::STRING,
                'failure_reason' => Types::STRING,
                'occurred_at' => Types::DATETIMETZ_IMMUTABLE,
                'event_updated_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $id;
    }

    public function markResolved(string $supplierCode, string $supplierHotelId, \DateTimeImmutable $updatedAt): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
UPDATE ingestion_failures
SET resolved_at = :resolved_at
WHERE supplier_code = :supplier_code
  AND supplier_hotel_id = :supplier_hotel_id
  AND resolved_at IS NULL
  AND event_updated_at IS NOT NULL
  AND event_updated_at < :updated_at
SQL,
            [
                'resolved_at' => $this->clock->now(),
                'supplier_code' => $supplierCode,
                'supplier_hotel_id' => $supplierHotelId,
                'updated_at' => $updatedAt,
            ],
            [
                'resolved_at' => Types::DATETIMETZ_IMMUTABLE,
                'supplier_code' => Types::STRING,
                'supplier_hotel_id' => Types::STRING,
                'updated_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }
}
