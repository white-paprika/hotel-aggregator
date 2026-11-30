<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\LwwWriteResult;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\CanonicalHotelDomainMapper;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\CanonicalHotel as HotelEntity;
use App\Shared\Infrastructure\Persistence\Doctrine\SqlIdentifier;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine implementation of the canonical hotel repository port.
 */
final class DoctrineCanonicalHotelRepository implements CanonicalHotelRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CanonicalHotelDomainMapper $mapper,
    ) {
    }

    public function find(int $id): ?CanonicalHotel
    {
        $entity = $this->entityManager->find(HotelEntity::class, $id);

        return $entity !== null ? $this->mapper->toDomain($entity) : null;
    }

    public function findByCity(string $city): array
    {
        $entities = $this->entityManager->getRepository(HotelEntity::class)
            ->findBy(['city' => $city]);

        return array_map(
            fn (HotelEntity $entity): CanonicalHotel => $this->mapper->toDomain($entity),
            $entities,
        );
    }

    public function insert(CanonicalHotel $hotel): int
    {
        $values = $this->columnValues($hotel);
        $columns = array_keys($values);

        $sql = sprintf(
            'INSERT INTO canonical_hotels (%s) VALUES (%s) RETURNING id',
            SqlIdentifier::columnList($columns),
            self::placeholders($columns),
        );

        $id = $this->entityManager->getConnection()->executeQuery(
            $sql,
            $values,
            $this->types(),
        )->fetchOne();

        return $this->returnedId($id, 'INSERT ... RETURNING id');
    }

    public function upsertLww(CanonicalHotel $hotel): LwwWriteResult
    {
        $values = $this->columnValues($hotel);
        $columns = array_keys($values);

        $sql = sprintf(
            <<<'SQL'
INSERT INTO canonical_hotels (id, %s)
VALUES (:id, %s)
ON CONFLICT (id) DO UPDATE SET
    %s
WHERE canonical_hotels.updated_at < excluded.updated_at
RETURNING (xmax = 0)::int AS inserted
SQL,
            SqlIdentifier::columnList($columns),
            self::placeholders($columns),
            self::setClause($columns),
        );

        $params = $values + ['id' => $hotel->getId()->getValue()];
        $types = $this->types() + ['id' => Types::BIGINT];

        $row = $this->entityManager->getConnection()
            ->executeQuery($sql, $params, $types)
            ->fetchAssociative();

        // no RETURNING row => the WHERE guard suppressed the update: stale
        if ($row === false) {
            return LwwWriteResult::StaleSkipped;
        }

        $inserted = $row['inserted'] ?? null;
        if (!is_int($inserted) && !(is_string($inserted) && preg_match('/^[01]$/', $inserted) === 1)) {
            throw new \LogicException('upsertLww RETURNING returned an unexpected inserted flag.');
        }

        return (int) $inserted === 1 ? LwwWriteResult::Inserted : LwwWriteResult::Applied;
    }

    /**
     * Single source of truth for the column list: column name => bound value.
     * Both insert and upsert derive their column/placeholder/set lists from
     * the keys, so the schema order can never drift across statements.
     *
     * @return array<string, mixed>
     */
    private function columnValues(CanonicalHotel $hotel): array
    {
        return [
            'name' => $hotel->getName(),
            'city' => $hotel->getCity()->getValue(),
            'address' => $hotel->getAddress(),
            'normalized_address' => $hotel->getNormalizedAddress(),
            'latitude' => $hotel->getGeoPoint()->getLatitude(),
            'longitude' => $hotel->getGeoPoint()->getLongitude(),
            'star_rating' => $hotel->getStarRating()->getValue(),
            'description' => $hotel->getDescription(),
            'check_in_time' => $hotel->getCheckInTime(),
            'check_out_time' => $hotel->getCheckOutTime(),
            'photos' => $hotel->getPhotos(),
            'primary_supplier_code' => $hotel->getPrimarySupplierCode(),
            'updated_at' => $hotel->getUpdatedAt(),
        ];
    }

    /**
     * Normalizes a DBAL RETURNING scalar (int on some drivers, numeric string
     * on others) into an int — the cast is guarded, not assumed.
     */
    private function returnedId(mixed $raw, string $what): int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }

        throw new \LogicException(sprintf('%s did not return an integer id (%s).', $what, get_debug_type($raw)));
    }

    /**
     * Renders `name, city, ...` as `:name, :city, ...` for the VALUES list.
     *
     * @param list<string> $columns
     */
    private static function placeholders(array $columns): string
    {
        SqlIdentifier::assertList($columns);

        return implode(', ', array_map(
            static fn (string $column): string => ':' . $column,
            $columns,
        ));
    }

    /**
     * Renders the `ON CONFLICT` update list: `name = excluded.name, city = excluded.city, ...`.
     *
     * @param list<string> $columns
     */
    private static function setClause(array $columns): string
    {
        SqlIdentifier::assertList($columns);

        return implode(', ', array_map(
            static fn (string $column): string => $column . ' = excluded.' . $column,
            $columns,
        ));
    }

    /**
     * Explicit DBAL type for every column of columnValues(): no bound value
     * may rely on the driver's default string coercion.
     *
     * @return array<string, string>
     */
    private function types(): array
    {
        return [
            'name' => Types::STRING,
            'city' => Types::STRING,
            'address' => Types::STRING,
            'normalized_address' => Types::STRING,
            'latitude' => Types::FLOAT,
            'longitude' => Types::FLOAT,
            'star_rating' => Types::INTEGER,
            'description' => Types::STRING,
            'check_in_time' => Types::STRING,
            'check_out_time' => Types::STRING,
            'photos' => 'jsonb',
            'primary_supplier_code' => Types::STRING,
            'updated_at' => Types::DATETIMETZ_IMMUTABLE,
        ];
    }
}
