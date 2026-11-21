<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Repository;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\CanonicalHotelDomainMapper;
use App\CatalogFeature\Infrastructure\Persistence\Doctrine\Entity\CanonicalHotel as HotelEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Doctrine implementation of the canonical hotel repository port.
 */
final class DoctrineCanonicalHotelRepository implements CanonicalHotelRepositoryInterface
{
    private const COLUMNS = 'name, city, address, normalized_address, latitude, longitude,
        star_rating, description, check_in_time, check_out_time, photos,
        primary_supplier_code, updated_at';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CanonicalHotelDomainMapper $mapper,
    ) {
    }

    public function ping(): bool
    {
        try {
            $this->entityManager->getConnection()->executeQuery('SELECT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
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
        $sql = sprintf(
            'INSERT INTO canonical_hotels (%s) VALUES (%s) RETURNING id',
            self::COLUMNS,
            ':name, :city, :address, :normalized_address, :latitude, :longitude,
             :star_rating, :description, :check_in_time, :check_out_time, :photos,
             :primary_supplier_code, :updated_at',
        );

        $id = $this->entityManager->getConnection()->executeQuery(
            $sql,
            $this->bind($hotel),
            $this->types(),
        )->fetchOne();

        return (int) $id;
    }

    public function upsertLww(CanonicalHotel $hotel): bool
    {
        $sql = <<<'SQL'
INSERT INTO canonical_hotels (id, name, city, address, normalized_address, latitude, longitude,
                              star_rating, description, check_in_time, check_out_time, photos,
                              primary_supplier_code, updated_at)
VALUES (:id, :name, :city, :address, :normalized_address, :latitude, :longitude,
        :star_rating, :description, :check_in_time, :check_out_time, :photos,
        :primary_supplier_code, :updated_at)
ON CONFLICT (id) DO UPDATE SET
    name = excluded.name,
    city = excluded.city,
    address = excluded.address,
    normalized_address = excluded.normalized_address,
    latitude = excluded.latitude,
    longitude = excluded.longitude,
    star_rating = excluded.star_rating,
    description = excluded.description,
    check_in_time = excluded.check_in_time,
    check_out_time = excluded.check_out_time,
    photos = excluded.photos,
    primary_supplier_code = excluded.primary_supplier_code,
    updated_at = excluded.updated_at
WHERE canonical_hotels.updated_at < excluded.updated_at
SQL;

        $params = $this->bind($hotel) + ['id' => $hotel->getId()->getValue()];
        $types = $this->types() + ['id' => Types::BIGINT];

        return $this->entityManager->getConnection()
            ->executeStatement($sql, $params, $types) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function bind(CanonicalHotel $hotel): array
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
     * @return array<string, mixed>
     */
    private function types(): array
    {
        return [
            'photos' => 'jsonb',
            'updated_at' => Types::DATETIMETZ_IMMUTABLE,
        ];
    }
}
