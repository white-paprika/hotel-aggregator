<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;

/**
 * Domain port for canonical hotel persistence. Implemented in the
 * Infrastructure layer (Doctrine); the domain never knows the storage.
 */
interface CanonicalHotelRepositoryInterface
{
    /**
     * Bare connectivity probe (no schema required).
     */
    public function ping(): bool;

    public function find(int $id): ?CanonicalHotel;

    /**
     * @return CanonicalHotel[]
     */
    public function findByCity(string $city): array;

    /**
     * Inserts a new golden record and returns its id.
     */
    public function insert(CanonicalHotel $hotel): int;

    /**
     * Atomic last-write-wins write of an existing golden record: applies only
     * when the stored row is older than the given one; recreates the row when
     * it is missing (self-healing totality — see LwwWriteResult).
     */
    public function upsertLww(CanonicalHotel $hotel): LwwWriteResult;
}
