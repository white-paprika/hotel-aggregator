<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Doctrine implementation of the provenance-bridge repository port. Raw SQL
 * upserts — flush-independent, so the pull and the writer commit exactly what
 * they execute regardless of the EntityManager's unit of work.
 */
final class DoctrineSupplierHotelLinkRepository implements SupplierHotelLinkRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function find(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
    {
        return $this->findState($supplierCode, $supplierHotelId, false);
    }

    public function findForUpdate(string $supplierCode, string $supplierHotelId): ?SupplierHotelLinkState
    {
        return $this->findState($supplierCode, $supplierHotelId, true);
    }

    private function findState(string $supplierCode, string $supplierHotelId, bool $forUpdate): ?SupplierHotelLinkState
    {
        $sql = 'SELECT canonical_hotel_id, match_method, confidence_score, is_locked, raw_payload
                FROM supplier_hotel_links
                WHERE supplier_code = :supplier_code AND supplier_hotel_id = :supplier_hotel_id';

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->entityManager->getConnection()->executeQuery(
            $sql,
            [
                'supplier_code' => $supplierCode,
                'supplier_hotel_id' => $supplierHotelId,
            ],
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new SupplierHotelLinkState(
            $row['canonical_hotel_id'] !== null ? (int) $row['canonical_hotel_id'] : null,
            $this->decodeJson($row['raw_payload']),
            (string) $row['match_method'],
            (string) $row['confidence_score'],
            (bool) $row['is_locked'],
        );
    }

    public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
    {
        $this->upsertRawMany([
            new SupplierHotelLinkSnapshot($supplierCode, $supplierHotelId, $rawPayload),
        ]);
    }

    public function upsertRawMany(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $tuples = [];
        $params = [];
        $types = [];

        foreach (array_values($rows) as $i => $row) {
            $tuples[] = sprintf(
                '(:code_%1$d, :hotel_%1$d, NULL, \'auto\', \'1.00\', false, :raw_%1$d, :linked_%1$d)',
                $i,
            );

            $params += [
                'code_' . $i => $row->supplierCode,
                'hotel_' . $i => $row->supplierHotelId,
                'raw_' . $i => $row->rawPayload,
                'linked_' . $i => $this->clock->now(),
            ];
            $types += [
                'raw_' . $i => 'jsonb',
                'linked_' . $i => Types::DATETIMETZ_IMMUTABLE,
            ];
        }

        $this->entityManager->getConnection()->executeStatement(
            sprintf(
                <<<'SQL'
INSERT INTO supplier_hotel_links
    (supplier_code, supplier_hotel_id, canonical_hotel_id, match_method,
     confidence_score, is_locked, raw_payload, linked_at)
VALUES %s
ON CONFLICT (supplier_code, supplier_hotel_id) DO UPDATE SET
    raw_payload = excluded.raw_payload,
    linked_at = excluded.linked_at
SQL,
                implode(', ', $tuples),
            ),
            $params,
            $types,
        );
    }

    public function attachCanonical(
        string $supplierCode,
        string $supplierHotelId,
        int $canonicalHotelId,
        array $rawPayload,
    ): void {
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
INSERT INTO supplier_hotel_links
    (supplier_code, supplier_hotel_id, canonical_hotel_id, match_method,
     confidence_score, is_locked, raw_payload, linked_at)
VALUES
    (:supplier_code, :supplier_hotel_id, :canonical_hotel_id, 'auto', '1.00', false, :raw_payload, :linked_at)
ON CONFLICT (supplier_code, supplier_hotel_id) DO UPDATE SET
    canonical_hotel_id = excluded.canonical_hotel_id,
    match_method = excluded.match_method,
    linked_at = excluded.linked_at
SQL,
            [
                'supplier_code' => $supplierCode,
                'supplier_hotel_id' => $supplierHotelId,
                'canonical_hotel_id' => $canonicalHotelId,
                'raw_payload' => $rawPayload,
                'linked_at' => $this->clock->now(),
            ],
            [
                'canonical_hotel_id' => Types::BIGINT,
                'raw_payload' => 'jsonb',
                'linked_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
    }

    /**
     * @param mixed $value jsonb column as returned by pdo_pgsql (string) or already decoded
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
