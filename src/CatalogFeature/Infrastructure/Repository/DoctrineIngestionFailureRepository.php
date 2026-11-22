<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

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
        string $failureReason,
    ): string {
        $id = (string) Uuid::v7();

        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
INSERT INTO ingestion_failures (id, message_id, supplier_code, supplier_hotel_id, failure_reason, occurred_at)
VALUES (:id, :message_id, :supplier_code, :supplier_hotel_id, :failure_reason, :occurred_at)
SQL,
            [
                'id' => $id,
                'message_id' => $messageId,
                'supplier_code' => $supplierCode,
                'supplier_hotel_id' => $supplierHotelId,
                'failure_reason' => $failureReason,
                'occurred_at' => $this->clock->now(),
            ],
            [
                'id' => Types::GUID,
                'message_id' => Types::GUID,
                'occurred_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return $id;
    }
}
