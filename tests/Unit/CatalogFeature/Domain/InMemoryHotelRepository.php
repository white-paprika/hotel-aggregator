<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\Entity\Hotel;
use App\CatalogFeature\Domain\Repository\HotelRepositoryInterface;
use App\CatalogFeature\Domain\ValueObject\City;

/**
 * In-memory fake of the repository port — lets the domain interactors be tested
 * with zero framework or storage dependencies.
 */
final class InMemoryHotelRepository implements HotelRepositoryInterface
{
    /** @var Hotel[] */
    private array $hotels;

    public function __construct(
        private readonly bool $pingResult = true,
        Hotel ...$hotels,
    ) {
        $this->hotels = $hotels;
    }

    public function ping(): bool
    {
        return $this->pingResult;
    }

    public function findByCity(City $city): array
    {
        return array_values(array_filter(
            $this->hotels,
            static fn (Hotel $hotel): bool => $hotel->getCity()->getValue() === $city->getValue(),
        ));
    }

    public function count(): int
    {
        return count($this->hotels);
    }
}
