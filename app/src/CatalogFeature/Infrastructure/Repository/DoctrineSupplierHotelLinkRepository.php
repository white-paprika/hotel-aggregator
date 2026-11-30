<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Repository\SupplierHotelLinkRepositoryInterface;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkSnapshot;
use App\CatalogFeature\Domain\Repository\SupplierHotelLinkState;
use App\Shared\Infrastructure\Persistence\Doctrine\BatchInsertBuilder;
use App\Shared\Infrastructure\Persistence\Doctrine\SqlIdentifier;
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
    /** Single source of truth for the batch column order (upsertLww style). */
    private const COLUMNS = [
        'supplier_code',
        'supplier_hotel_id',
        'canonical_hotel_id',
        'match_method',
        'confidence_score',
        'is_locked',
        'raw_payload',
        'linked_at',
    ];

    /** @var array<string, mixed> */
    private const TYPES = [
        'supplier_code' => Types::STRING,
        'supplier_hotel_id' => Types::STRING,
        'canonical_hotel_id' => Types::BIGINT,
        'match_method' => Types::STRING,
        'confidence_score' => Types::STRING,
        'is_locked' => Types::BOOLEAN,
        'raw_payload' => 'jsonb',
        'linked_at' => Types::DATETIMETZ_IMMUTABLE,
    ];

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
            [
                'supplier_code' => Types::STRING,
                'supplier_hotel_id' => Types::STRING,
            ],
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $canonicalId = $row['canonical_hotel_id'] ?? null;
        $matchMethod = $row['match_method'] ?? null;
        $confidence = $row['confidence_score'] ?? null;
        $isLocked = $row['is_locked'] ?? null;
        $rawPayload = $row['raw_payload'] ?? null;

        if (
            ($canonicalId !== null && !is_int($canonicalId) && !(is_string($canonicalId) && preg_match('/^-?\d+$/', $canonicalId) === 1))
            || !is_string($matchMethod)
            || !is_string($confidence)
            || !is_bool($isLocked)
        ) {
            throw new \LogicException('supplier_hotel_links returned an unexpected row shape.');
        }

        return new SupplierHotelLinkState(
            $canonicalId !== null ? (int) $canonicalId : null,
            $this->decodeJson($rawPayload),
            $matchMethod,
            $confidence,
            $isLocked,
        );
    }

    public function upsertRaw(string $supplierCode, string $supplierHotelId, array $rawPayload): void
    {
        $this->upsertRawMany([
            new SupplierHotelLinkSnapshot($supplierCode, $supplierHotelId, $rawPayload),
        ]);
    }

    /**
     * @param SupplierHotelLinkSnapshot[] $rows
     */
    public function upsertRawMany(array $rows): void
    {
        $batch = new BatchInsertBuilder(self::COLUMNS, self::TYPES);

        foreach ($rows as $row) {
            $batch->addRow([
                'supplier_code' => $row->supplierCode,
                'supplier_hotel_id' => $row->supplierHotelId,
                'canonical_hotel_id' => null,
                'match_method' => 'auto',
                'confidence_score' => '1.00',
                'is_locked' => false,
                'raw_payload' => $row->rawPayload,
                'linked_at' => $this->clock->now(),
            ]);
        }

        if ($batch->isEmpty()) {
            return;
        }

        $values = $batch->values();

        $this->entityManager->getConnection()->executeStatement(
            sprintf(
                <<<'SQL'
INSERT INTO supplier_hotel_links (%s)
VALUES %s
ON CONFLICT (supplier_code, supplier_hotel_id) DO UPDATE SET
    raw_payload = excluded.raw_payload,
    linked_at = excluded.linked_at
SQL,
                SqlIdentifier::columnList($batch->columns()),
                $values->sql,
            ),
            $values->params,
            $values->types,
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
                'supplier_code' => Types::STRING,
                'supplier_hotel_id' => Types::STRING,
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
            return $this->stringKeyed($value);
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $this->stringKeyed($decoded) : [];
        }

        return [];
    }

    /**
     * Rebuilds the array keeping only string keys — the raw_payload contract
     * is a JSON object, so a non-string key means the column is corrupt and
     * the entry is dropped.
     *
     * @param array<mixed, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }
}
