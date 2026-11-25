<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\Entity\CanonicalHotel;
use App\CatalogFeature\Domain\Repository\CanonicalHotelRepositoryInterface;
use App\CatalogFeature\Domain\Repository\LwwWriteResult;

/**
 * In-memory fake of the repository port — lets the domain interactors be tested
 * with zero framework or storage dependencies.
 */
final class InMemoryHotelRepository implements CanonicalHotelRepositoryInterface
{
    /** @var array<int, CanonicalHotel> */
    private array $hotels = [];

    private int $nextId = 1;

    public function __construct(
        private readonly bool $pingResult = true,
        CanonicalHotel ...$hotels,
    ) {
        foreach ($hotels as $hotel) {
            $id = $hotel->getId()->getValue() ?? $this->nextId++;
            $this->hotels[$id] = $hotel;
        }
    }

    public function ping(): bool
    {
        return $this->pingResult;
    }

    public function find(int $id): ?CanonicalHotel
    {
        return $this->hotels[$id] ?? null;
    }

    public function findByCity(string $city): array
    {
        return array_values(array_filter(
            $this->hotels,
            static fn (CanonicalHotel $hotel): bool => $hotel->getCity()->getValue() === $city,
        ));
    }

    public function insert(CanonicalHotel $hotel): int
    {
        $id = $this->nextId++;
        $this->hotels[$id] = $hotel;

        return $id;
    }

    public function upsertLww(CanonicalHotel $hotel): LwwWriteResult
    {
        $id = $hotel->getId()->getValue();
        if ($id === null) {
            return LwwWriteResult::StaleSkipped;
        }

        $stored = $this->hotels[$id] ?? null;
        if ($stored === null) {
            $this->hotels[$id] = $hotel;

            return LwwWriteResult::Inserted;
        }

        if ($stored->getUpdatedAt() >= $hotel->getUpdatedAt()) {
            return LwwWriteResult::StaleSkipped;
        }

        $this->hotels[$id] = $hotel;

        return LwwWriteResult::Applied;
    }
}
