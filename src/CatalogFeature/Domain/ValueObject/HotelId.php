<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

/**
 * Immutable canonical hotel identifier. Null only before persistence.
 */
final class HotelId
{
    public function __construct(private readonly ?int $id)
    {
    }

    public function getValue(): ?int
    {
        return $this->id;
    }

    public function __toString(): string
    {
        return (string) $this->id;
    }
}
